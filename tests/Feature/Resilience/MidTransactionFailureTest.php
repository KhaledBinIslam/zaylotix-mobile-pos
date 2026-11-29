<?php

namespace Tests\Feature\Resilience;

use App\Models\ActivityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\Phase3Fixture;
use Tests\TestCase;

/**
 * Stability audit (2026-11-28) — "what if the transaction fails half-way?".
 *
 * Every money/stock endpoint writes an activity-log line as its last step. Here that step is made to THROW, exactly as
 * a database timeout, a deadlock or a full disk would at any point of the request. The contract:
 *   - the person gets a clean server-error answer (never a half-success), with the incident reference and no SQL/stack;
 *   - NOTHING was left behind: balances, stock, dues, payables and every ledger table are exactly as before.
 * An endpoint that still "succeeds" when its audit line cannot be written would be an audit gap and is reported by name.
 */
class MidTransactionFailureTest extends TestCase
{
    use Phase3Fixture, RefreshDatabase;

    private const TABLES = ['sales', 'sale_items', 'sale_payments', 'returns', 'purchases', 'expenses', 'payments', 'supplier_payments', 'supplier_returns', 'damages', 'stock_intakes', 'product_sources', 'activity_logs'];

    private function counts(): array
    {
        return collect(self::TABLES)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }

    public function test_when_the_last_step_of_a_money_or_stock_request_fails_nothing_is_left_half_written(): void
    {
        $this->p3Boot(['expenses', 'parties', 'purchases', 'suppliers', 'damages', 'stock_count', 'product_variants', 'returns']);
        $p = $this->p3Product('Shoe', 60, 100, 50);
        $v = $this->p3Variant($this->p3Product('Boot', 70, 150, 0), 'M', 20, ['price' => 150, 'cost' => 70]);
        $boot = DB::table('products')->where('name', 'Boot')->value('id');
        $customer = $this->p3Customer('01711111111', 500);
        $supplier = $this->p3Supplier('Acme', 900);
        // a finished bill to return / void, created while everything still works
        $sale = $this->p3Sell([['product_id' => $p->id, 'qty' => 2]], [['method' => 'cash', 'amount' => 200]]);
        $item = $this->p3ItemId($sale);
        $salePurchase = $this->p3As()->post('/app/purchases', ['amount' => 90, 'method' => 'cash', 'status' => 'received', 'product_id' => $p->id, 'qty' => 3, 'cost' => 30]);
        $this->assertLessThan(400, $salePurchase->status());

        $attempts = [
            'return' => fn () => $this->p3As()->postJson('/app/returns/process', ['sale_id' => $sale->id, 'action' => 'refund', 'reason' => 'QA', 'lines' => [['sale_item_id' => $item, 'qty' => 1, 'condition' => 'resalable']]]),
            'void a bill' => fn () => $this->p3As()->delete("/app/sales/{$sale->id}", ['reason' => 'QA mid failure']),
            'expense' => fn () => $this->p3As()->post('/app/expenses', ['amount' => 40, 'method' => 'cash', 'memo' => 'QA']),
            'purchase' => fn () => $this->p3As()->post('/app/purchases', ['amount' => 80, 'method' => 'cash', 'status' => 'received', 'supplier_id' => $supplier->id, 'product_id' => $p->id, 'qty' => 2, 'cost' => 40]),
            'customer payment' => fn () => $this->p3As()->post("/app/customers/{$customer->id}/payments", ['amount' => 100, 'method' => 'cash']),
            'supplier payment' => fn () => $this->p3As()->post("/app/suppliers/{$supplier->id}/payments", ['amount' => 100, 'method' => 'cash']),
            'supplier return' => fn () => $this->p3As()->postJson('/app/supplier-returns', ['supplier_id' => $supplier->id, 'settlement_method' => 'cash', 'reason' => 'QA', 'lines' => [['product_id' => $p->id, 'qty' => 1, 'amount' => 40]]]),
            'stock-in' => fn () => $this->p3As()->post("/app/products/{$p->id}/stock-in", ['qty' => 5, 'cost' => 50]),
            'size stock-in' => fn () => $this->p3As()->post("/app/product-variants/{$v->id}/stock-in", ['qty' => 3, 'cost' => 80]),
            'damage' => fn () => $this->p3As()->post('/app/damages', ['product_id' => $p->id, 'qty' => 1, 'reason' => 'QA']),
        ];

        ActivityLog::creating(function () {
            throw new \RuntimeException('QA: simulated failure at the last step (SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded)');
        });

        $failedCleanly = [];
        $succeededAnyway = [];
        foreach ($attempts as $name => $call) {
            $snapBefore = $this->p3Snap();
            $before = $this->counts();

            $r = $call();

            if ($r->status() < 400) {
                $succeededAnyway[] = $name;   // it wrote money without being able to write its audit line — reported below
                continue;
            }
            $this->assertSame(500, $r->status(), "{$name}: a failure at the last step must be a plain server error, got ".$r->status());
            $body = (string) $r->getContent();
            $this->assertStringNotContainsString('SQLSTATE', $body, "{$name}: the database error text must not reach the browser");
            $this->assertStringNotContainsString('Lock wait timeout', $body, "{$name}: no internal detail in the answer");
            $this->assertStringNotContainsString('QueryException', $body);
            $this->assertStringNotContainsString('.php', $body, "{$name}: no file path in the answer");
            $this->p3AssertSame($snapBefore, $this->p3Snap(), "{$name}: balances, stock, dues and payables moved although the request failed");
            $this->assertSame($before, $this->counts(), "{$name}: a ledger row was left behind although the request failed");
            $failedCleanly[] = $name;
        }

        $this->assertGreaterThanOrEqual(10, count($failedCleanly), 'the test must really have exercised the endpoints; failed cleanly: '.implode(', ', $failedCleanly));
        $this->assertSame([], $succeededAnyway, 'endpoints that changed state although their audit line could not be written (audit gap): '.implode(', ', $succeededAnyway));
    }

    /** checkout and stock count write no audit line by design, so their late failure is injected at the row that really comes late */
    public function test_checkout_and_stock_count_also_roll_back_completely_when_a_late_row_fails(): void
    {
        $this->p3Boot(['stock_count']);
        $a = $this->p3Product('A', 10, 20, 30);
        $b = $this->p3Product('B', 10, 20, 30);

        // checkout: the bill row, the first line and the stock decrement succeed — the SECOND line fails
        $lines = 0;
        \App\Models\SaleItem::creating(function () use (&$lines) {
            if (++$lines === 2) {
                throw new \RuntimeException('QA: simulated failure on the second bill line (SQLSTATE[40001]: Deadlock found)');
            }
        });
        $snap = $this->p3Snap();
        $counts = $this->counts();
        $r = $this->p3As()->postJson('/app/pos/checkout', ['items' => [['product_id' => $a->id, 'qty' => 2], ['product_id' => $b->id, 'qty' => 3]], 'payments' => [['method' => 'cash', 'amount' => 100]]]);
        $this->assertSame(500, $r->status());
        $this->assertStringNotContainsString('SQLSTATE', (string) $r->getContent());
        $this->p3AssertSame($snap, $this->p3Snap(), 'checkout left stock/cash moved after failing on its second line');
        $this->assertSame($counts, $this->counts(), 'checkout left a bill or a bill line behind');

        // stock count: the stock was already adjusted when the count record itself fails
        \App\Models\StockCount::creating(function () {
            throw new \RuntimeException('QA: simulated failure writing the count record');
        });
        $snap = $this->p3Snap();
        $r = $this->p3As()->post('/app/stock-count', ['counts' => [['product_id' => $a->id, 'counted' => 7]]]);
        $this->assertSame(500, $r->status());
        $this->p3AssertSame($snap, $this->p3Snap(), 'a failed stock count must not leave the stock changed');
    }

    public function test_a_failed_request_can_simply_be_repeated_once_the_failure_is_gone(): void
    {
        $this->p3Boot(['expenses']);
        $listener = false;
        ActivityLog::creating(function () use (&$listener) {
            if ($listener) {
                throw new \RuntimeException('QA: simulated failure');
            }
        });
        $cash = (float) DB::table('shops')->where('id', $this->shop->id)->value('cash_balance');

        $listener = true;
        $first = $this->p3As()->post('/app/expenses', ['amount' => 40, 'method' => 'cash', 'memo' => 'retry']);
        $this->assertSame(500, $first->status());
        $this->assertEquals($cash, (float) DB::table('shops')->where('id', $this->shop->id)->value('cash_balance'));

        $listener = false;   // the database is healthy again
        $second = $this->p3As()->post('/app/expenses', ['amount' => 40, 'method' => 'cash', 'memo' => 'retry']);
        $this->assertLessThan(400, $second->status());
        $this->assertEquals($cash - 40, (float) DB::table('shops')->where('id', $this->shop->id)->value('cash_balance'), 'exactly one expense after the retry, not two');
        $this->assertSame(1, DB::table('expenses')->count());
    }
}
