<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockInPayment;
use App\Models\Supplier;
use App\Support\Ledger\Anchors;
use App\Support\Ledger\Books;
use App\Support\Ledger\Chart;
use App\Support\Ledger\Journal;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * Owner decision 2026-12-03: what a stock-in screen pays to a supplier appears in the double-entry books. The stock-in sheet, the
 * opening-stock grid and the supplier-lot sheet take goods in and pay for them (cash / bank) or put the price on the supplier's account
 * (credit) through SupplierPayable::apply, which now also saves WHEN, HOW and HOW MUCH. These tests drive the real screens and check that
 * the books account for every taka the balances moved — and that a stock-in with no supplier or no payment method still moves nothing.
 */
class StockInPaymentBooksTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    private const FROM = '2000-01-01';

    private function boot(array $features = []): array
    {
        [$shop, $owner] = $this->createShopWithOwner(['cash_balance' => 50000, 'bank_balance' => 10000]);
        foreach (array_merge(['suppliers', 'product_variants', 'opening_stock', 'accounting_ledger', 'accounts'], $features) as $f) {
            $this->grantFeature($shop, $f);
        }
        Tenancy::set($shop->id);
        $this->actingAs($owner, 'web');

        return [$shop, $owner];
    }

    private function trial(int $shopId): array
    {
        Tenancy::clear();

        return Books::trial([$shopId], self::FROM, now()->toDateString());
    }

    private function net(array $voucher, string $account): float
    {
        return round(array_sum(array_map(fn ($l) => $l['a'] === $account ? $l['dr'] - $l['cr'] : 0.0, $voucher['lines'])), 2);
    }

    public function test_every_stock_in_screen_records_what_it_paid_and_the_books_show_it(): void
    {
        [$shop, $owner] = $this->boot();
        $supplier = Supplier::create(['name' => 'Jubilee', 'payable' => 0]);
        $plain = Product::create(['shop_id' => $shop->id, 'name' => 'Power X', 'cost' => 1600, 'price' => 2290, 'stock' => 0]);
        $shoe = Product::create(['shop_id' => $shop->id, 'name' => 'Shoe', 'cost' => 1600, 'price' => 2290, 'stock' => 0]);
        $variant = ProductVariant::create(['shop_id' => $shop->id, 'product_id' => $shoe->id, 'size' => '42', 'stock' => 0, 'cost' => 1600]);
        $suit = Product::create(['shop_id' => $shop->id, 'name' => 'Boiler Suit', 'cost' => 650, 'price' => 1090, 'stock' => 0]);
        $m = ProductVariant::create(['shop_id' => $shop->id, 'product_id' => $suit->id, 'size' => 'M', 'stock' => 0]);
        $l = ProductVariant::create(['shop_id' => $shop->id, 'product_id' => $suit->id, 'size' => 'L', 'stock' => 0]);
        $start = Anchors::today([$shop->id]);

        // the simple stock-in sheet: on credit (8,000 owed), then paid in cash (3,200)
        $this->post(route('app.products.stockIn', $plain->id), ['qty' => 5, 'cost' => 1600, 'supplier_id' => $supplier->id, 'payment_method' => 'credit'])->assertSessionHasNoErrors();
        $this->post(route('app.products.stockIn', $plain->id), ['qty' => 2, 'cost' => 1600, 'supplier_id' => $supplier->id, 'payment_method' => 'cash'])->assertSessionHasNoErrors();
        // the size sheet: paid by bank (5,100)
        $this->post(route('app.productVariants.stockIn', $variant->id), ['qty' => 3, 'cost' => 1700, 'supplier_id' => $supplier->id, 'payment_method' => 'bank'])->assertSessionHasNoErrors();
        // the opening-stock grid: one payment for the whole submission, 4 x 650 + 2 x 700 = 4,000 on credit
        $this->post(route('app.products.openingStock', $suit->id), [
            'supplier_id' => $supplier->id, 'default_cost' => 650, 'payment_method' => 'credit',
            'cells' => [['variant_id' => $m->id, 'qty' => 4], ['variant_id' => $l->id, 'qty' => 2, 'cost' => 700]],
        ])->assertSessionHasNoErrors();

        // one saved payment per screen action: when, how, how much, to whom
        $rows = StockInPayment::withoutGlobalScopes()->where('shop_id', $shop->id)->orderBy('id')->get();
        $this->assertSame(['credit', 'cash', 'bank', 'credit'], $rows->pluck('method')->all());
        $this->assertEquals([8000.0, 3200.0, 5100.0, 4000.0], $rows->map(fn ($r) => (float) $r->amount)->all());
        $this->assertSame([$supplier->id], $rows->pluck('supplier_id')->unique()->values()->all());
        $this->assertSame(now()->toDateString(), $rows[0]->date->toDateString());
        $this->assertEquals($owner->id, $rows[0]->user_id);

        // the books: every voucher balances, and cash, bank, payable and stock all OPEN at what the shop started with — every taka the
        // balances moved has its voucher
        Tenancy::clear();
        $book = Journal::build([$shop->id], self::FROM, now()->toDateString());
        $stockIns = array_values(array_filter($book['vouchers'], fn ($v) => $v['type'] === 'stock-in'));
        $this->assertCount(4, $stockIns);
        foreach ($stockIns as $v) {
            $this->assertSame(round(array_sum(array_column($v['lines'], 'dr')), 2), round(array_sum(array_column($v['lines'], 'cr')), 2));
            $this->assertSame($this->net($v, Chart::INV_GOODS), -$this->net($v, Chart::CASH) - $this->net($v, Chart::BANK) - $this->net($v, Chart::AP), 'goods in = money out or owed');
        }
        $this->assertSame(8000.0, -$this->net($stockIns[0], Chart::AP));
        $this->assertSame('Jubilee', $stockIns[0]['lines'][1]['party']['name'], 'the supplier ledger can show it');
        $this->assertSame(-3200.0, $this->net($stockIns[1], Chart::CASH));
        $this->assertSame(-5100.0, $this->net($stockIns[2], Chart::BANK));

        $t = $this->trial($shop->id);
        $this->assertSame(0, $t['unbalanced']);
        foreach ([Chart::CASH, Chart::BANK, Chart::AP, Chart::INV_GOODS] as $code) {
            $this->assertEquals((float) ($start[$code] ?? 0), (float) collect($t['rows'])->firstWhere('code', $code)['opening'], "opening of {$code} equals the start");
        }
        $this->assertEquals(12000.0, (float) $supplier->fresh()->payable, '8,000 + 4,000 on credit');

        // the supplier's own ledger runs to what is owed
        $l = Books::ledger([$shop->id], self::FROM, now()->toDateString(), Chart::AP, 's:'.$supplier->id);
        $this->assertEquals(0.0, $l['opening']);
        $this->assertEquals(12000.0, $l['closing']);
    }

    public function test_the_supplier_lot_sheet_is_booked_too(): void
    {
        [$shop] = $this->boot(['source_lines']);
        $supplier = Supplier::create(['name' => 'Sujon', 'payable' => 0]);
        $product = Product::create(['shop_id' => $shop->id, 'name' => 'Boiler Suit', 'cost' => 650, 'price' => 1090, 'stock' => 0]);
        $variant = ProductVariant::create(['shop_id' => $shop->id, 'product_id' => $product->id, 'size' => 'M', 'stock' => 0]);
        $start = Anchors::today([$shop->id]);

        $this->post(route('app.productSources.stockInVariant', $variant->id), ['supplier_id' => $supplier->id, 'qty' => 4, 'cost' => 700, 'payment_method' => 'credit'])->assertSessionHasNoErrors();
        $this->post(route('app.productSources.stockInVariant', $variant->id), ['supplier_id' => $supplier->id, 'qty' => 1, 'cost' => 700, 'payment_method' => 'cash'])->assertSessionHasNoErrors();

        $this->assertEquals([2800.0, 700.0], StockInPayment::withoutGlobalScopes()->where('shop_id', $shop->id)->orderBy('id')->pluck('amount')->map(fn ($a) => (float) $a)->all());
        $t = $this->trial($shop->id);
        $this->assertSame(0, $t['unbalanced']);
        foreach ([Chart::CASH, Chart::BANK, Chart::AP, Chart::INV_GOODS] as $code) {
            $this->assertEquals((float) ($start[$code] ?? 0), (float) collect($t['rows'])->firstWhere('code', $code)['opening'], "opening of {$code} equals the start");
        }
    }

    public function test_a_stock_in_with_no_supplier_or_no_payment_method_moves_no_money_and_leaves_no_record(): void
    {
        [$shop] = $this->boot();
        $supplier = Supplier::create(['name' => 'Jubilee', 'payable' => 0]);
        $product = Product::create(['shop_id' => $shop->id, 'name' => 'Power X', 'cost' => 1000, 'price' => 1500, 'stock' => 0]);
        $start = Anchors::today([$shop->id]);

        $this->post(route('app.products.stockIn', $product->id), ['qty' => 2, 'cost' => 1000])->assertSessionHasNoErrors(); // no supplier, no method
        $this->post(route('app.products.stockIn', $product->id), ['qty' => 1, 'cost' => 1000, 'supplier_id' => $supplier->id])->assertSessionHasNoErrors(); // a supplier, no method
        $this->post(route('app.products.stockIn', $product->id), ['qty' => 1, 'cost' => 1000, 'payment_method' => 'cash'])->assertSessionHasNoErrors(); // a method, no supplier

        $this->assertSame(0, StockInPayment::withoutGlobalScopes()->count());
        $this->assertEquals(50000.0, (float) $shop->fresh()->cash_balance);
        $this->assertEquals(0.0, (float) $supplier->fresh()->payable);
        $t = $this->trial($shop->id);
        // the stock is on the shelf but nothing says what it cost or who paid: it shows in the stock's opening balance (documented in the books)
        $this->assertEquals(4000.0, (float) collect($t['rows'])->firstWhere('code', Chart::INV_GOODS)['opening'] - (float) ($start[Chart::INV_GOODS] ?? 0));
        $this->assertEquals(0, $t['vouchers']);
    }

    public function test_another_businesss_stock_in_payments_are_not_in_my_books(): void
    {
        [$shop] = $this->boot();
        $supplier = Supplier::create(['name' => 'Mine', 'payable' => 0]);
        $product = Product::create(['shop_id' => $shop->id, 'name' => 'Item', 'cost' => 100, 'price' => 150, 'stock' => 0]);
        $this->post(route('app.products.stockIn', $product->id), ['qty' => 2, 'cost' => 100, 'supplier_id' => $supplier->id, 'payment_method' => 'cash'])->assertSessionHasNoErrors();

        [$other] = $this->createShopWithOwner(['cash_balance' => 1]);
        \Illuminate\Support\Facades\DB::table('stock_in_payments')->insert(['shop_id' => $other->id, 'supplier_id' => null, 'method' => 'cash', 'amount' => 999, 'date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);

        Tenancy::clear();
        $mine = array_values(array_filter(Journal::build([$shop->id], self::FROM, now()->toDateString())['vouchers'], fn ($v) => $v['type'] === 'stock-in'));
        $this->assertCount(1, $mine);
        $this->assertSame(-200.0, $this->net($mine[0], Chart::CASH));
    }
}
