<?php

namespace App\Support\Tables;

use App\Models\Scopes\TenantScope;
use App\Models\Supplier;

/** One supplier's statement — credit purchases, payments, goods returned — with what is owed after each. */
class SupplierLedgerTable extends PartyLedgerTable
{
    public function key(): string
    {
        return 'supplier-ledger';
    }

    public function title(): array
    {
        return ['bn' => 'সাপ্লায়ার লেজার', 'en' => 'Supplier ledger'];
    }

    public function description(): array
    {
        return ['bn' => 'একজন সাপ্লায়ারের বাকিতে কেনা, পরিশোধ ও চলতি দেনা', 'en' => 'One supplier\'s credit purchases, payments and what is owed after each'];
    }

    public function note(): array
    {
        return $this->derivedNote('সাপ্লায়ার বেছে নিন।', 'Pick the supplier above.');
    }

    protected function partyType(): string
    {
        return 's';
    }

    protected function parties(array $shopIds): array
    {
        $ids = $this->activeIds('suppliers', 'payable', $shopIds, 'supplier_id', [['purchases', 'supplier_id'], ['supplier_payments', 'supplier_id']]);

        return Supplier::withoutGlobalScope(TenantScope::class)->whereIn('shop_id', $shopIds)->whereIn('id', $ids ?: [0])->orderBy('name')->limit(500)->get(['id', 'name', 'phone'])
            ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name.($s->phone ? ' · '.$s->phone : '')])->all();
    }
}
