<?php

namespace App\Support\Tables;

use App\Models\Customer;
use App\Models\Scopes\BusinessScope;

/** One customer's statement — credit bills, collections, refunds applied to the due — with the balance after each. */
class CustomerLedgerTable extends PartyLedgerTable
{
    public function key(): string
    {
        return 'customer-ledger';
    }

    public function title(): array
    {
        return ['bn' => 'কাস্টমার লেজার', 'en' => 'Customer ledger'];
    }

    public function description(): array
    {
        return ['bn' => 'একজন কাস্টমারের বাকিতে কেনা, পরিশোধ ও চলতি বাকি', 'en' => 'One customer\'s credit bills, payments and the balance after each'];
    }

    public function note(): array
    {
        return $this->derivedNote('কাস্টমার বেছে নিন।', 'Pick the customer above.');
    }

    protected function partyType(): string
    {
        return 'c';
    }

    protected function parties(array $shopIds): array
    {
        $ids = $this->activeIds('customers', 'due', $shopIds, 'customer_id', [['sales', 'customer_id'], ['payments', 'customer_id']]);

        return Customer::withoutGlobalScope(BusinessScope::class)->whereIn('shop_id', $shopIds)->whereIn('id', $ids ?: [0])->orderBy('name')->limit(500)->get(['id', 'name', 'phone'])
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name.($c->phone ? ' · '.$c->phone : '')])->all();
    }
}
