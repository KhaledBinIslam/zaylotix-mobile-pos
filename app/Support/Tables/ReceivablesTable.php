<?php

namespace App\Support\Tables;

use App\Models\Customer;
use App\Models\Scopes\BusinessScope;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Receivables — who owes the business money. Every customer with a balance due, biggest first, with when they last bought and when
 * they last paid, so the owner knows whom to chase. Customers are shared across a business's branches, so this lists the whole
 * business whichever branch is chosen; the total is the "owed by customers" line of the Balance Sheet.
 */
class ReceivablesTable extends TableDefinition
{
    // a collected payment that was later voided (and the negative compensating row the void writes) is not a payment the customer made
    private const LAST_PAYMENT = '(select max(p.date) from payments p where p.customer_id = customers.id and p.amount > 0 and p.voided_at is null)';

    private const LAST_SALE = '(select max(s.date) from sales s where s.customer_id = customers.id and s.voided_at is null)';

    public function key(): string
    {
        return 'receivables';
    }

    public function title(): array
    {
        return ['bn' => 'পাওনা (কাস্টমারের বাকি)', 'en' => 'Receivables (customer dues)'];
    }

    public function description(): array
    {
        return ['bn' => 'কার কাছে কত টাকা পাওনা, শেষ কবে কিনেছে ও শেষ কবে দিয়েছে', 'en' => 'Who owes how much, when they last bought and last paid'];
    }

    public function group(): string
    {
        return 'accounts';
    }

    public function permission(): ?string
    {
        return 'due';
    }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'bn' => 'কাস্টমার', 'en' => 'Customer', 'type' => 'text', 'sort' => 'customers.name'],
            ['key' => 'phone', 'bn' => 'ফোন', 'en' => 'Phone', 'type' => 'text', 'sort' => 'customers.phone'],
            ['key' => 'due', 'bn' => 'বাকি', 'en' => 'Due', 'type' => 'money', 'sort' => 'customers.due'],
            ['key' => 'last_sale', 'bn' => 'শেষ কেনা', 'en' => 'Last purchase', 'type' => 'date', 'sort' => self::LAST_SALE],
            ['key' => 'last_payment', 'bn' => 'শেষ পরিশোধ', 'en' => 'Last payment', 'type' => 'date', 'sort' => self::LAST_PAYMENT],
            ['key' => 'limit', 'bn' => 'বাকির সীমা', 'en' => 'Credit limit', 'type' => 'money', 'sort' => 'customers.credit_limit', 'hidden' => true],
            ['key' => 'spent', 'bn' => 'মোট কেনা', 'en' => 'Total spent', 'type' => 'money', 'sort' => 'customers.total_spent', 'hidden' => true],
        ];
    }

    public function query(array $shopIds, Request $request): Builder
    {
        // a customer belongs to the whole business (every branch sees the same list)
        return Customer::withoutGlobalScope(BusinessScope::class)->whereIn('customers.shop_id', Tenancy::businessShopIds((int) $shopIds[0]))
            ->where('customers.due', '>', 0)
            ->select('customers.*')
            ->selectRaw(self::LAST_SALE.' as last_sale, '.self::LAST_PAYMENT.' as last_payment');
    }

    public function searchable(): array
    {
        return ['customers.name', 'customers.phone'];
    }

    public function defaultSort(): array
    {
        return ['due', 'desc'];
    }

    public function rows(Collection $records, array $shopIds): array
    {
        return $records->map(fn ($c) => [
            '_id' => $c->id, 'name' => $c->name, 'phone' => $c->phone ?: '—', 'due' => (float) $c->due,
            'last_sale' => $c->last_sale ? substr((string) $c->last_sale, 0, 10) : null,
            'last_payment' => $c->last_payment ? substr((string) $c->last_payment, 0, 10) : null,
            'limit' => $c->credit_limit !== null ? (float) $c->credit_limit : null, 'spent' => (float) $c->total_spent,
        ])->all();
    }

    public function summary(Builder $filtered): array
    {
        $t = $this->aggregate($filtered, ['count(*) as n', 'coalesce(sum(customers.due), 0) as due']);

        return ['name' => (int) $t->n.' জন', 'due' => round((float) $t->due, 2)];
    }
}
