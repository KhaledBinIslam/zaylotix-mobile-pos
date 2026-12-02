<?php

namespace App\Support\Tables;

use App\Models\Courier;
use App\Models\OnlineOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Rider ledger: one row per rider per day — orders given that day, how many were delivered, the cash collected on them, what has been handed in and what is still with the rider. */
class RiderLedgerTable extends TableDefinition
{
    public function key(): string
    {
        return 'rider-ledger';
    }

    public function title(): array
    {
        return ['bn' => 'রাইডার লেজার (দিনভিত্তিক)', 'en' => 'Rider ledger (daily)'];
    }

    public function description(): array
    {
        return ['bn' => 'প্রতিদিন প্রতিটি রাইডারের অর্ডার, তোলা টাকা, জমা ও বাকি', 'en' => 'Per rider per day: orders, collection, submitted and outstanding'];
    }

    public function group(): string
    {
        return 'sales';
    }

    public function permission(): ?string
    {
        return 'online_business';
    }

    public function feature(): ?string
    {
        return 'online_business';
    }

    public function defaultDays(): ?int
    {
        return 30;
    }

    public function dateColumn(): ?string
    {
        return 'online_orders.created_at';
    }

    public function columns(): array
    {
        return [
            ['key' => 'date', 'bn' => 'তারিখ', 'en' => 'Date', 'type' => 'date', 'sort' => 'day'],
            ['key' => 'rider', 'bn' => 'রাইডার', 'en' => 'Rider', 'type' => 'text', 'sort' => 'couriers.name'],
            ['key' => 'assigned', 'bn' => 'দেওয়া অর্ডার', 'en' => 'Assigned orders', 'type' => 'number', 'sort' => 'assigned'],
            ['key' => 'delivered', 'bn' => 'ডেলিভারি হয়েছে', 'en' => 'Delivered orders', 'type' => 'number', 'sort' => 'delivered'],
            ['key' => 'collection', 'bn' => 'মোট তোলা টাকা', 'en' => 'Total collection', 'type' => 'money', 'sort' => 'collection'],
            ['key' => 'submitted', 'bn' => 'জমা দেওয়া', 'en' => 'Submitted amount', 'type' => 'money', 'sort' => 'submitted'],
            // MariaDB will not use the alias of an aggregate inside an expression, so the sort spells the aggregates out
            ['key' => 'outstanding', 'bn' => 'বাকি', 'en' => 'Outstanding balance', 'type' => 'money', 'sort' => "(sum(case when online_orders.status = 'delivered' then online_orders.cod_amount else 0 end) - sum(case when online_orders.status = 'delivered' and online_orders.cod_settled_at is not null then online_orders.cod_amount else 0 end))"],
            ['key' => 'status', 'bn' => 'অবস্থা', 'en' => 'Status', 'type' => 'badge'],
        ];
    }

    public function query(array $shopIds, Request $request): Builder
    {
        return OnlineOrder::withoutGlobalScopes()->whereIn('online_orders.shop_id', $shopIds)->whereNotNull('online_orders.courier_id')
            ->join('couriers', 'couriers.id', '=', 'online_orders.courier_id')
            ->selectRaw('date(online_orders.created_at) as day, online_orders.courier_id as courier_id, couriers.name as rider_name')
            ->selectRaw('count(*) as assigned')
            ->selectRaw("sum(case when online_orders.status = 'delivered' then 1 else 0 end) as delivered")
            ->selectRaw("sum(case when online_orders.status = 'delivered' then online_orders.cod_amount else 0 end) as collection")
            ->selectRaw("sum(case when online_orders.status = 'delivered' and online_orders.cod_settled_at is not null then online_orders.cod_amount else 0 end) as submitted")
            ->groupByRaw('date(online_orders.created_at), online_orders.courier_id, couriers.name');
    }

    public function tieBreaker(Builder $q): ?string
    {
        return null;
    }

    public function searchable(): array
    {
        return ['couriers.name'];
    }

    public function filters(array $shopIds): array
    {
        $riders = Courier::withoutGlobalScopes()->whereIn('shop_id', $shopIds)->orderBy('name')->get(['id', 'name']);

        return [['key' => 'rider', 'bn' => 'রাইডার', 'en' => 'Rider', 'options' => $riders->map(fn ($c) => ['value' => (string) $c->id, 'bn' => $c->name, 'en' => $c->name])->all()]];
    }

    public function applyFilter(Builder $q, string $key, string $value, Request $request): void
    {
        if ($key === 'rider') {
            $q->where('online_orders.courier_id', (int) $value);
        }
    }

    public function rows(Collection $records, array $shopIds): array
    {
        return $records->map(function ($r) {
            $out = round((float) $r->collection - (float) $r->submitted, 2);

            return [
                '_id' => $r->day.'-'.$r->courier_id,
                'date' => (string) $r->day,
                'rider' => $r->rider_name,
                'assigned' => (int) $r->assigned,
                'delivered' => (int) $r->delivered,
                'collection' => (float) $r->collection,
                'submitted' => (float) $r->submitted,
                'outstanding' => $out,
                'status' => $out > 0.01 ? ['v' => 'বাকি', 'badge' => 'amber'] : ['v' => 'পরিষ্কার', 'badge' => 'green'],
            ];
        })->all();
    }

    public function summary(Builder $filtered): array
    {
        $t = $this->aggregate($filtered, [
            'count(*) as assigned',
            "coalesce(sum(case when online_orders.status = 'delivered' then 1 else 0 end), 0) as delivered",
            "coalesce(sum(case when online_orders.status = 'delivered' then online_orders.cod_amount else 0 end), 0) as collection",
            "coalesce(sum(case when online_orders.status = 'delivered' and online_orders.cod_settled_at is not null then online_orders.cod_amount else 0 end), 0) as submitted",
        ]);

        return ['assigned' => (int) $t->assigned, 'delivered' => (int) $t->delivered, 'collection' => (float) $t->collection, 'submitted' => (float) $t->submitted, 'outstanding' => round((float) $t->collection - (float) $t->submitted, 2)];
    }
}
