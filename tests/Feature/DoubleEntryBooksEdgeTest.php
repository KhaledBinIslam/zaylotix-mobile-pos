<?php

namespace Tests\Feature;

use App\Support\Ledger\Anchors;
use App\Support\Ledger\Books;
use App\Support\Ledger\Chart;
use App\Support\Ledger\Journal;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\Phase3Fixture;
use Tests\TestCase;

/**
 * The awkward flows of a real shop — a bill voided after the customer had paid part of it, store credit spent against a due, a damaged
 * return, a refund set against a due, an exchange for something cheaper — each as the app really does it. After all of them the books
 * must still balance and still open at what the shop started with (see DoubleEntryBooksTest).
 */
class DoubleEntryBooksEdgeTest extends TestCase
{
    use Phase3Fixture, RefreshDatabase;

    private const FROM = '2000-01-01';

    private function opens(array $start): array
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $book = Journal::build([$this->shop->id], self::FROM, now()->toDateString());
        $bad = [];
        foreach ($book['vouchers'] as $v) {
            $dr = round(array_sum(array_column($v['lines'], 'dr')), 2);
            $cr = round(array_sum(array_column($v['lines'], 'cr')), 2);
            if ($dr !== $cr) {
                $bad[] = "voucher {$v['ref']} ({$v['type']}): Dr {$dr} Cr {$cr}";
            }
        }
        $t = Books::trial([$this->shop->id], self::FROM, now()->toDateString());
        foreach (Chart::anchored() as $code) {
            $row = collect($t['rows'])->firstWhere('code', $code);
            if (abs((float) $row['opening'] - (float) ($start[$code] ?? 0)) > 0.005) {
                $bad[] = sprintf('%s %s opens at %.2f, started with %.2f', $code, Chart::fixed()[$code]['en'], $row['opening'], $start[$code] ?? 0);
            }
        }

        return $bad;
    }

    public function test_a_bill_voided_after_the_customer_paid_part_of_it_and_the_store_credit_spent_later(): void
    {
        $this->p3Boot(['reports', 'due', 'accounting_ledger']);
        $a = $this->p3Product('Dish A', 60, 100, 500);
        $c = $this->p3Customer('01711111111');
        $start = Anchors::today([$this->shop->id]);

        $sale = $this->p3Sell([['product_id' => $a->id, 'qty' => 4]], [['method' => 'cash', 'amount' => 150]], ['customer_phone' => '01711111111', 'customer_name' => 'QA Customer']);
        $this->p3As()->post("/app/customers/{$c->id}/payments", ['amount' => 100, 'method' => 'cash', 'sale_id' => $sale->id])->assertSessionHasNoErrors();
        $this->p3Void($sale)->assertSessionHas('success');
        $this->assertEquals(100.0, (float) \Illuminate\Support\Facades\DB::table('customers')->where('id', $c->id)->value('advance_balance'), 'his 100 became store credit');

        $again = $this->p3Sell([['product_id' => $a->id, 'qty' => 3]], [['method' => 'cash', 'amount' => 100]], ['customer_phone' => '01711111111', 'customer_name' => 'QA Customer']);
        $this->p3As()->post("/app/customers/{$c->id}/payments/apply-advance")->assertSessionHasNoErrors();

        $this->assertSame([], $this->opens($start));
    }

    public function test_returns_of_every_kind_a_damaged_one_a_refund_against_the_due_and_an_exchange(): void
    {
        $this->p3Boot(['reports', 'due', 'accounting_ledger']);
        $a = $this->p3Product('Dish A', 60, 100, 500);
        $d = $this->p3Product('Cheap D', 10, 30, 500);
        $this->p3Customer('01711111111');
        $start = Anchors::today([$this->shop->id]);

        $cash = $this->p3Sell([['product_id' => $a->id, 'qty' => 2]], [['method' => 'cash', 'amount' => 200]]);
        $this->p3Return($cash, [['sale_item_id' => $this->p3ItemId($cash), 'qty' => 1, 'condition' => 'damaged']])->assertOk(); // refunded, goods thrown away

        $credit = $this->p3Sell([['product_id' => $a->id, 'qty' => 2]], [['method' => 'cash', 'amount' => 50]], ['customer_phone' => '01711111111', 'customer_name' => 'QA Customer']);
        $this->p3Return($credit, [['sale_item_id' => $this->p3ItemId($credit), 'qty' => 1, 'condition' => 'resalable']])->assertOk(); // the refund is set against what he owes

        $swap = $this->p3Sell([['product_id' => $a->id, 'qty' => 1]], [['method' => 'bkash', 'amount' => 100]]);
        $this->p3Return($swap, [['sale_item_id' => $this->p3ItemId($swap), 'qty' => 1, 'condition' => 'resalable']], 'exchange', ['new_items' => [['product_id' => $d->id, 'qty' => 1]]])->assertOk();

        $this->assertSame([], $this->opens($start));
    }
}
