<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Product;
use App\Support\Reports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * Business Dashboard's extra per-branch columns: gross -> net, and attendance.
 * (The page itself runs a MySQL-only month query, so the numbers are checked at their source.)
 */
class CompanyDashboardGrossNetTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    public function test_gross_discount_and_net_add_up_per_branch(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $p = Product::create(['shop_id' => $shop->id, 'name' => 'Frock', 'cost' => 300, 'price' => 1000, 'stock' => 20]);

        $this->actingAs($owner, 'web')->postJson('/app/pos/checkout', [
            'items' => [['product_id' => $p->id, 'qty' => 2, 'discount' => 100]],
            'discount' => 50,
            'payments' => [['method' => 'cash', 'amount' => 1850]],
        ])->assertOk();

        $today = now()->toDateString();
        $row = Reports::companyBranchExtras([$shop->id], $today, $today)[$shop->id];
        $this->assertEquals(2000, $row['gross_sales']);
        $this->assertEquals(150, $row['discount_total']);
        $this->assertEquals(0, $row['returns_total']);
        $this->assertEquals(1850, $row['net_sales']);
    }

    public function test_a_branch_with_no_sales_or_staff_reads_zero(): void
    {
        [$shop] = $this->createShopWithOwner();
        $today = now()->toDateString();
        $row = Reports::companyBranchExtras([$shop->id], $today, $today)[$shop->id];
        $this->assertSame(0.0, (float) $row['net_sales']);
        $this->assertSame(0, $row['att_employees']);
    }

    public function test_attendance_counts_todays_marks_and_the_range_days(): void
    {
        [$shop] = $this->createShopWithOwner();
        $mk = fn ($n) => Employee::create(['shop_id' => $shop->id, 'name' => $n, 'salary_type' => 'monthly', 'basic_salary' => 10000, 'joining_date' => now()->subMonth()->toDateString(), 'status' => 'active']);
        [$a, $b, $c] = [$mk('A'), $mk('B'), $mk('C')];
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();
        Attendance::create(['shop_id' => $shop->id, 'employee_id' => $a->id, 'date' => $today, 'status' => 'present']);
        Attendance::create(['shop_id' => $shop->id, 'employee_id' => $b->id, 'date' => $today, 'status' => 'absent']);
        Attendance::create(['shop_id' => $shop->id, 'employee_id' => $c->id, 'date' => $today, 'status' => 'leave']);
        Attendance::create(['shop_id' => $shop->id, 'employee_id' => $a->id, 'date' => $yesterday, 'status' => 'half_day']);

        $row = Reports::companyBranchExtras([$shop->id], $yesterday, $today)[$shop->id];
        $this->assertSame([3, 1, 1, 1], [$row['att_employees'], $row['att_today_present'], $row['att_today_absent'], $row['att_today_leave']]);
        $this->assertEquals(1.5, $row['att_range_present']); // one full day + one half day
        $this->assertSame([1, 1], [$row['att_range_absent'], $row['att_range_leave']]);
    }
}
