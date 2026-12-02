<?php

namespace App\Support\Tables;

use App\Models\Employee;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Staff pay for one month: basic salary, bonus, deductions, the net due, what was paid and what is left. Owner only. */
class EmployeesTable extends TableDefinition
{
    public function key(): string
    {
        return 'employees';
    }

    public function title(): array
    {
        return ['bn' => 'কর্মচারী ও বেতন', 'en' => 'Employees & payroll'];
    }

    public function description(): array
    {
        return ['bn' => 'মাসভিত্তিক বেতন: মূল বেতন, বোনাস, কর্তন, নিট বেতন, পরিশোধ ও বাকি', 'en' => 'Monthly pay: basic, bonus, deductions, net, paid and due'];
    }

    public function group(): string
    {
        return 'people';
    }

    public function ownerOnly(): bool
    {
        return true;
    }

    public function feature(): ?string
    {
        return 'hr_payroll';
    }

    private function month(Request $request): string
    {
        $m = (string) (($request->query('filters')['month'] ?? '') ?: '');

        return preg_match('/^\d{4}-\d{2}$/', $m) ? $m : now()->format('Y-m');
    }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'bn' => 'কর্মচারী', 'en' => 'Employee', 'type' => 'text', 'sort' => 'employees.name'],
            ['key' => 'role', 'bn' => 'পদবি', 'en' => 'Designation', 'type' => 'text', 'sort' => 'employees.designation'],
            ['key' => 'basic', 'bn' => 'মূল বেতন', 'en' => 'Basic salary', 'type' => 'money', 'sort' => 'basic'],
            ['key' => 'allowance', 'bn' => 'বোনাস/ভাতা', 'en' => 'Allowances', 'type' => 'money', 'sort' => 'bonus'],
            ['key' => 'deduction', 'bn' => 'কর্তন', 'en' => 'Deductions', 'type' => 'money', 'sort' => 'deduction'],
            ['key' => 'net', 'bn' => 'নিট বেতন', 'en' => 'Net salary', 'type' => 'money', 'sort' => '(basic + bonus - deduction)'],
            ['key' => 'paid', 'bn' => 'পরিশোধ', 'en' => 'Paid', 'type' => 'money', 'sort' => 'paid'],
            ['key' => 'due', 'bn' => 'বাকি', 'en' => 'Due', 'type' => 'money', 'sort' => '(basic + bonus - deduction - paid)'],
            ['key' => 'status', 'bn' => 'পেমেন্ট স্ট্যাটাস', 'en' => 'Payment status', 'type' => 'badge'],
        ];
    }

    public function query(array $shopIds, Request $request): Builder
    {
        $m = $this->month($request);
        $pay = 'sp.employee_id = employees.id and sp.month = ?';

        return Employee::withoutGlobalScopes()->whereIn('employees.shop_id', $shopIds)
            ->select('employees.*')
            ->selectRaw("coalesce((select sp.basic_salary from salary_payments sp where {$pay} order by sp.id desc limit 1), employees.basic_salary) as basic", [$m])
            ->selectRaw("(select coalesce(sum(sp.bonus), 0) from salary_payments sp where {$pay}) as bonus", [$m])
            ->selectRaw("(select coalesce(sum(sp.attendance_deduction + sp.advance_deduction), 0) from salary_payments sp where {$pay}) as deduction", [$m])
            ->selectRaw("(select coalesce(sum(sp.net_paid), 0) from salary_payments sp where {$pay}) as paid", [$m]);
    }

    public function searchable(): array
    {
        return ['employees.name', 'employees.designation', 'employees.phone'];
    }

    public function defaultSort(): array
    {
        return ['name', 'asc'];
    }

    public function filters(array $shopIds): array
    {
        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $d = now()->startOfMonth()->subMonths($i);
            $months[] = ['value' => $d->format('Y-m'), 'bn' => $d->format('m/Y'), 'en' => $d->format('M Y')];
        }

        return [
            ['key' => 'month', 'bn' => 'মাস', 'en' => 'Month', 'options' => $months, 'default' => now()->format('Y-m'), 'noAll' => true],
            ['key' => 'status', 'bn' => 'কর্মচারীর অবস্থা', 'en' => 'Employee status', 'options' => [['value' => 'active', 'bn' => 'চালু', 'en' => 'Active'], ['value' => 'inactive', 'bn' => 'বন্ধ', 'en' => 'Inactive']]],
        ];
    }

    public function applyFilter(Builder $q, string $key, string $value, Request $request): void
    {
        if ($key === 'status') {
            $q->where('employees.status', $value);
        }
    }

    public function rows(Collection $records, array $shopIds): array
    {
        return $records->map(function ($e) {
            $net = round((float) $e->basic + (float) $e->bonus - (float) $e->deduction, 2);
            $paid = (float) $e->paid;
            $due = round(max(0.0, $net - $paid), 2);

            return [
                '_id' => $e->id,
                'name' => $e->name,
                'role' => $e->designation ?: '—',
                'basic' => (float) $e->basic,
                'allowance' => (float) $e->bonus,
                'deduction' => (float) $e->deduction,
                'net' => $net,
                'paid' => $paid,
                'due' => $due,
                'status' => $due <= 0.01 && $paid > 0 ? ['v' => 'পরিশোধিত', 'badge' => 'green'] : ($paid > 0 ? ['v' => 'আংশিক', 'badge' => 'amber'] : ['v' => 'বাকি', 'badge' => 'red']),
            ];
        })->all();
    }

    public function summary(Builder $filtered): array
    {
        $rows = (clone $filtered)->get();
        $net = $rows->sum(fn ($e) => (float) $e->basic + (float) $e->bonus - (float) $e->deduction);
        $paid = (float) $rows->sum('paid');

        return ['name' => $rows->count().' জন', 'basic' => round((float) $rows->sum('basic'), 2), 'allowance' => round((float) $rows->sum('bonus'), 2), 'deduction' => round((float) $rows->sum('deduction'), 2),
            'net' => round($net, 2), 'paid' => round($paid, 2), 'due' => round(max(0.0, $net - $paid), 2)];
    }
}
