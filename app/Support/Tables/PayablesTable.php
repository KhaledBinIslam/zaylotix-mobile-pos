<?php

namespace App\Support\Tables;

use App\Models\Scopes\TenantScope;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Payables — whom the business owes. Every supplier with a balance payable, biggest first, with how much was ever bought from them and
 * when they were last paid. A credit purchase with no supplier chosen has nobody to be paid, so it is not a row here (the Balance Sheet
 * still counts it in "owed to suppliers").
 */
class PayablesTable extends TableDefinition
{
    private const LAST_PAYMENT = '(select max(sp.date) from supplier_payments sp where sp.supplier_id = suppliers.id)';

    private const LAST_PAID = '(select sp2.amount from supplier_payments sp2 where sp2.supplier_id = suppliers.id order by sp2.date desc, sp2.id desc limit 1)';

    private const BOUGHT = "(select coalesce(sum(pu.amount), 0) from purchases pu where pu.supplier_id = suppliers.id and pu.status = 'received')";

    public function key(): string
    {
        return 'payables';
    }

    public function title(): array
    {
        return ['bn' => 'দেনা (সাপ্লায়ারের পাওনা)', 'en' => 'Payables (supplier balances)'];
    }

    public function description(): array
    {
        return ['bn' => 'কাকে কত টাকা দিতে হবে, মোট কত কেনা হয়েছে ও শেষ কবে পরিশোধ', 'en' => 'Whom we owe how much, how much was bought and when we last paid'];
    }

    public function group(): string
    {
        return 'accounts';
    }

    public function permission(): ?string
    {
        return 'purchases';
    }

    public function feature(): ?string
    {
        return 'suppliers';
    }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'bn' => 'সাপ্লায়ার', 'en' => 'Supplier', 'type' => 'text', 'sort' => 'suppliers.name'],
            ['key' => 'phone', 'bn' => 'ফোন', 'en' => 'Phone', 'type' => 'text', 'sort' => 'suppliers.phone'],
            ['key' => 'payable', 'bn' => 'দিতে হবে', 'en' => 'We owe', 'type' => 'money', 'sort' => 'suppliers.payable'],
            ['key' => 'bought', 'bn' => 'মোট কেনা', 'en' => 'Total bought', 'type' => 'money', 'sort' => self::BOUGHT],
            ['key' => 'last_payment', 'bn' => 'শেষ পরিশোধ', 'en' => 'Last payment', 'type' => 'date', 'sort' => self::LAST_PAYMENT],
            ['key' => 'last_paid', 'bn' => 'শেষ পরিশোধের পরিমাণ', 'en' => 'Last amount paid', 'type' => 'money', 'sort' => self::LAST_PAID, 'hidden' => true],
            ['key' => 'branch', 'bn' => 'শাখা', 'en' => 'Branch', 'type' => 'text', 'hidden' => true],
        ];
    }

    public function query(array $shopIds, Request $request): Builder
    {
        return Supplier::withoutGlobalScope(TenantScope::class)->whereIn('suppliers.shop_id', $shopIds)
            ->where('suppliers.payable', '>', 0)
            ->leftJoin('shops', 'shops.id', '=', 'suppliers.shop_id')
            ->select('suppliers.*', 'shops.name as branch_name')
            ->selectRaw(self::BOUGHT.' as bought, '.self::LAST_PAYMENT.' as last_payment, '.self::LAST_PAID.' as last_paid');
    }

    public function searchable(): array
    {
        return ['suppliers.name', 'suppliers.phone'];
    }

    public function defaultSort(): array
    {
        return ['payable', 'desc'];
    }

    public function rows(Collection $records, array $shopIds): array
    {
        return $records->map(fn ($s) => [
            '_id' => $s->id, 'name' => $s->name, 'phone' => $s->phone ?: '—', 'payable' => (float) $s->payable, 'bought' => (float) $s->bought,
            'last_payment' => $s->last_payment ? substr((string) $s->last_payment, 0, 10) : null,
            'last_paid' => $s->last_paid !== null ? (float) $s->last_paid : null, 'branch' => $s->branch_name,
        ])->all();
    }

    public function summary(Builder $filtered): array
    {
        $t = $this->aggregate($filtered, ['count(*) as n', 'coalesce(sum(suppliers.payable), 0) as payable']);

        return ['name' => (int) $t->n.' জন', 'payable' => round((float) $t->payable, 2)];
    }
}
