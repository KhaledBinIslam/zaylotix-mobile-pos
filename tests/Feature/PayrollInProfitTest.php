<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\SalaryPayment;
use App\Support\Reports;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\Phase3Fixture;
use Tests\TestCase;

/**
 * Owner decision 2026-12-03: salaries paid through the HR screen reduce net profit — until then they took money out of the drawer but no
 * profit figure (Reports, Daily Khata, Dashboard, P&L, Accounts) felt them. What counts is what was paid out PLUS the part taken back from
 * a salary advance (the advance itself was cash handed out earlier and was never an expense), on the day it was paid.
 */
class PayrollInProfitTest extends TestCase
{
    use Phase3Fixture, RefreshDatabase;

    private Employee $employee;

    private function boot(): void
    {
        $this->p3Boot(['reports', 'expenses', 'hr_payroll', 'accounting_ledger'], ['cash_balance' => 100000]);
        $this->employee = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Karim', 'salary_type' => 'monthly', 'basic_salary' => 15000, 'joining_date' => now()->subYear()->toDateString(), 'status' => 'active']);
    }

    private function table(string $key): array
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $r = $this->actingAs($this->owner, 'web')->get('/app/tables/'.$key);
        $r->assertOk();

        return $r->original->getData()['page']['props'];
    }

    private function line(array $rows, string $en): ?array
    {
        return collect($rows)->first(fn ($x) => (is_array($x['line'] ?? null) ? ($x['line']['en'] ?? null) : ($x['line'] ?? null)) === $en);
    }

    /** a day's trading: 10 dishes sold at 100 that cost 60 (profit 400 after nothing else), and a 200 expense */
    private function trade(): void
    {
        $p = $this->p3Product('Dish', 60, 100, 100);
        $this->p3Sell([['product_id' => $p->id, 'qty' => 10]], [['method' => 'cash', 'amount' => 1000]]);
        $this->p3As()->post('/app/expenses', ['amount' => 200, 'method' => 'cash', 'memo' => 'gas'])->assertSessionHasNoErrors();
    }

    public function test_a_salary_paid_through_hr_reduces_net_profit_everywhere_and_an_advance_does_not_until_it_is_taken_back(): void
    {
        $this->boot();
        $this->trade();
        $today = now()->toDateString();

        // an advance is cash handed out — it is not an expense, so no profit figure moves yet
        $this->p3As()->post("/app/employees/{$this->employee->id}/advances", ['amount' => 3000, 'method' => 'cash'])->assertSessionHasNoErrors();
        $before = Reports::rangeStats($today, $today);
        $this->assertEquals(0.0, $before['payroll']);
        $this->assertEquals(200.0, $before['exp']);
        $this->assertEquals(200.0, $before['net'], '400 profit - 200 expense; the advance is not a cost');

        // the salary: 12,500 paid out and 3,000 taken back from the advance = a cost of 15,500 (basic 15,000 + bonus 500)
        $this->p3As()->post("/app/employees/{$this->employee->id}/salary", ['month' => now()->format('Y-m'), 'bonus' => 500, 'advance_deduction' => 3000, 'net_paid' => 12500, 'method' => 'cash'])->assertSessionHasNoErrors();

        Tenancy::clear();
        Tenancy::set($this->shop->id);
        $r = Reports::rangeStats($today, $today);
        $this->assertEquals(15500.0, $r['payroll']);
        $this->assertEquals(15700.0, $r['exp'], 'expenses = the 200 recorded + the 15,500 salary');
        $this->assertEquals(-15300.0, $r['net'], '400 profit - 200 - 15,500');
        Tenancy::clear();

        $c = Reports::combinedRangeStats([$this->shop->id], $today, $today);
        $this->assertEquals(15500.0, $c['payroll']);
        $this->assertEquals(-15300.0, $c['net']);

        // the Daily Khata: the day's expense carries the salary and its net equals the report's
        $k = Reports::dailyKhata([$this->shop->id], $today, $today);
        $this->assertEquals(15700.0, $k['totals']['expense']);
        $this->assertEquals(-15300.0, $k['totals']['net']);

        // the Reports page and the P&L table
        $page = $this->p3As()->get('/app/reports?preset=today')->assertOk()->original->getData()['page']['props'];
        $this->assertEquals(15500.0, $page['stats']['payroll']);
        $this->assertEquals(-15300.0, $page['stats']['net']);
        $pl = $this->table('profit-loss')['rows'];
        $this->assertEquals(15500.0, $this->line($pl, 'Salaries paid through HR payroll')['amount']);
        $this->assertEquals(15700.0, $this->line($pl, 'Total expenses')['amount']);
        $this->assertEquals(-15300.0, $this->line($pl, 'Net profit')['amount']);

        // the expense summary has the salary as a line of its own and its total is the P&L's total expenses
        $es = $this->table('expense-summary');
        $payroll = collect($es['rows'])->first(fn ($x) => is_array($x['category'] ?? null) ? false : str_contains((string) ($x['category'] ?? ''), 'HR payroll'));
        $this->assertNotNull($payroll);
        $this->assertEquals(15500.0, $payroll['amount']);
        $this->assertEquals(1, $payroll['count']);
        $this->assertEquals(12500.0, $payroll['cash'], 'what left the drawer the day the salary was paid');
        $this->assertEquals(15700.0, $es['summary']['amount'], 'the total is the P&L total expenses');

        // the Accounts page's all-time expense figure
        $acc = $this->p3As()->get('/app/accounts')->assertOk()->original->getData()['page']['props'];
        $this->assertEquals(15700.0, $acc['totalExpenses']);
    }

    public function test_only_the_range_a_salary_was_paid_in_feels_it_and_a_shop_without_payroll_sees_no_change(): void
    {
        $this->boot();
        $this->trade();
        // paid last month (by its paid_date), not today
        SalaryPayment::create(['shop_id' => $this->shop->id, 'employee_id' => $this->employee->id, 'month' => now()->subMonth()->format('Y-m'), 'basic_salary' => 15000, 'present_days' => 30, 'absent_days' => 0,
            'attendance_deduction' => 0, 'bonus' => 0, 'advance_deduction' => 1000, 'net_paid' => 14000, 'method' => 'bank', 'paid_date' => now()->subMonth()->toDateString()]);

        $today = now()->toDateString();
        $month = now()->subMonth()->toDateString();
        $this->assertEquals(0.0, Reports::combinedRangeStats([$this->shop->id], $today, $today)['payroll'], 'not paid today');
        $wide = Reports::combinedRangeStats([$this->shop->id], $month, $today);
        $this->assertEquals(15000.0, $wide['payroll'], '14,000 paid + 1,000 taken back from an advance');
        $this->assertEquals(200.0 + 15000.0, $wide['exp']);
        $this->assertEquals(400.0 - 200.0 - 15000.0, $wide['net']);

        // a shop that never ran payroll: no payroll line anywhere
        [$other, $otherOwner] = $this->createShopWithOwner(['cash_balance' => 5000]);
        foreach (['reports', 'expenses', 'accounts'] as $f) {
            $this->grantFeature($other, $f);
        }
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $r = $this->actingAs($otherOwner, 'web')->get('/app/tables/profit-loss')->assertOk()->original->getData()['page']['props']['rows'];
        $this->assertNull($this->line($r, 'Salaries paid through HR payroll'));
        $this->assertEquals(0.0, Reports::combinedRangeStats([$other->id], $month, $today)['payroll'], "another business's payroll is nobody else's cost");
    }

    public function test_the_books_and_the_reports_now_agree_about_payroll(): void
    {
        $this->boot();
        $this->trade();
        $this->p3As()->post("/app/employees/{$this->employee->id}/salary", ['month' => now()->format('Y-m'), 'bonus' => 0, 'advance_deduction' => 0, 'net_paid' => 15000, 'method' => 'cash'])->assertSessionHasNoErrors();

        Tenancy::clear();
        $check = \App\Support\Ledger\Books::check([$this->shop->id], now()->toDateString(), now()->toDateString());
        $this->assertSame(0.0, round($check['unexplained'], 2), 'the books count the salary as a cost, and so do the Reports');
        $this->assertArrayNotHasKey('payroll', array_column($check['items'], 'amount', 'key'), 'payroll is no longer a reason the two can differ');
        $this->assertEquals(-14800.0, $check['reports_net']);
        $this->assertEquals(-14800.0, $check['ledger_net']);
    }
}
