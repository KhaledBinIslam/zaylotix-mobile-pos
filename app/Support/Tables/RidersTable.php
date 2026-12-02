<?php

namespace App\Support\Tables;

use App\Models\Courier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Delivery riders: how many orders each was given, delivered, still carries, the cash he collected, what he handed in and what
 * he still owes the restaurant. Riders are the "couriers" of the Online Business module (own riders or a courier company).
 */
class RidersTable extends TableDefinition
{
    private const BEFORE = '0001-01-01';

    private const AFTER = '9999-12-31';

    public function key(): string
    {
        return 'riders';
    }

    public function title(): array
    {
        return ['bn' => 'ডেলিভারি রাইডার', 'en' => 'Delivery riders'];
    }

    public function description(): array
    {
        return ['bn' => 'কোন রাইডারকে কয়টা অর্ডার, কত টাকা তুলেছে, কত জমা দিয়েছে, কত বাকি', 'en' => 'Orders given, delivered, cash collected, handed in and outstanding per rider'];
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

    public function showsDateFilter(): bool
    {
        return true;
    }

    public function defaultDays(): ?int
    {
        return 30;
    }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'bn' => 'রাইডার', 'en' => 'Rider', 'type' => 'text', 'sort' => 'couriers.name'],
            ['key' => 'assigned', 'bn' => 'দেওয়া অর্ডার', 'en' => 'Assigned', 'type' => 'number', 'sort' => 'assigned'],
            ['key' => 'delivered', 'bn' => 'ডেলিভারি হয়েছে', 'en' => 'Delivered', 'type' => 'number', 'sort' => 'delivered'],
            ['key' => 'pending', 'bn' => 'পথে/বাকি', 'en' => 'Pending', 'type' => 'number', 'sort' => 'pending'],
            ['key' => 'failed', 'bn' => 'ব্যর্থ/ফেরত', 'en' => 'Failed / returned', 'type' => 'number', 'sort' => 'failed', 'hidden' => true],
            ['key' => 'value', 'bn' => 'অর্ডারের মোট', 'en' => 'Order value', 'type' => 'money', 'sort' => 'order_value'],
            ['key' => 'collection', 'bn' => 'তোলা টাকা', 'en' => 'Total collection', 'type' => 'money', 'sort' => 'collection'],
            ['key' => 'submitted', 'bn' => 'জমা দিয়েছে', 'en' => 'Submitted', 'type' => 'money', 'sort' => 'submitted'],
            ['key' => 'outstanding', 'bn' => 'বাকি (রাইডারের কাছে)', 'en' => 'Outstanding', 'type' => 'money', 'sort' => '(collection - submitted)'],
            ['key' => 'status', 'bn' => 'অবস্থা', 'en' => 'Status', 'type' => 'badge'],
            ['key' => 'actions', 'bn' => 'অ্যাকশন', 'en' => 'Actions', 'type' => 'actions'],
        ];
    }

    /** the sub-select SQL (and its two date bindings) for one figure of a rider within the chosen period — the columns and the balance filter use the very same SQL */
    private function figure(string $kind, Request $request): array
    {
        [$from, $to] = $this->range($request);
        $b = [$from ?? self::BEFORE, $to ?? self::AFTER];
        $own = 'o.courier_id = couriers.id and date(o.created_at) >= ? and date(o.created_at) <= ?';
        $sql = match ($kind) {
            'assigned' => "(select count(*) from online_orders o where {$own})",
            'delivered' => "(select count(*) from online_orders o where {$own} and o.status = 'delivered')",
            'pending' => "(select count(*) from online_orders o where {$own} and o.status in ('handed_to_courier', 'in_transit'))",
            'failed' => "(select count(*) from online_orders o where {$own} and o.status in ('failed', 'returning', 'returned'))",
            'order_value' => "(select coalesce(sum(s.total), 0) from online_orders o join sales s on s.id = o.sale_id where {$own} and o.status = 'delivered')",
            'collection' => "(select coalesce(sum(o.cod_amount), 0) from online_orders o where {$own} and o.status = 'delivered')",
            'submitted' => "(select coalesce(sum(o.cod_amount), 0) from online_orders o where {$own} and o.status = 'delivered' and o.cod_settled_at is not null)",
        };

        return [$sql, $b];
    }

    public function query(array $shopIds, Request $request): Builder
    {
        $q = Courier::withoutGlobalScopes()->whereIn('couriers.shop_id', $shopIds)->select('couriers.*');
        foreach (['assigned', 'delivered', 'pending', 'failed', 'order_value', 'collection', 'submitted'] as $kind) {
            [$sql, $b] = $this->figure($kind, $request);
            $q->selectRaw($sql.' as '.$kind, $b);
        }

        return $q;
    }

    public function searchable(): array
    {
        return ['couriers.name'];
    }

    public function defaultSort(): array
    {
        return ['name', 'asc'];
    }

    public function filters(array $shopIds): array
    {
        return [['key' => 'balance', 'bn' => 'টাকার অবস্থা', 'en' => 'Balance', 'options' => [['value' => 'owes', 'bn' => 'বাকি আছে', 'en' => 'Owes money'], ['value' => 'clear', 'bn' => 'পরিষ্কার', 'en' => 'Clear']]]];
    }

    public function applyFilter(Builder $q, string $key, string $value, Request $request): void
    {
        // the balance is computed from sub-selects, so it is judged on the same expressions the columns show
        if ($key === 'balance') {
            [$c, $cb] = $this->figure('collection', $request);
            [$s, $sb] = $this->figure('submitted', $request);
            $q->whereRaw("({$c} - {$s}) ".($value === 'owes' ? '> 0.01' : '<= 0.01'), array_merge($cb, $sb));
        }
    }

    public function rows(Collection $records, array $shopIds): array
    {
        return $records->map(function ($c) {
            $out = round((float) $c->collection - (float) $c->submitted, 2);

            return [
                '_id' => $c->id,
                'name' => $c->name,
                'assigned' => (int) $c->assigned,
                'delivered' => (int) $c->delivered,
                'pending' => (int) $c->pending,
                'failed' => (int) $c->failed,
                'value' => (float) $c->order_value,
                'collection' => (float) $c->collection,
                'submitted' => (float) $c->submitted,
                'outstanding' => $out,
                'status' => $out > 0.01 ? ['v' => 'বাকি', 'badge' => 'amber'] : ['v' => 'পরিষ্কার', 'badge' => 'green'],
                'actions' => [['bn' => 'বিস্তারিত', 'en' => 'Details', 'href' => route('app.couriers.show', $c->id)]],
            ];
        })->all();
    }

    public function summary(Builder $filtered): array
    {
        // sums of the columns the rows show; the select list is rebuilt by the caller's clone, so aggregate from the same sub-selects
        $rows = (clone $filtered)->get();

        return [
            'name' => $rows->count().' জন', 'assigned' => (int) $rows->sum('assigned'), 'delivered' => (int) $rows->sum('delivered'), 'pending' => (int) $rows->sum('pending'),
            'failed' => (int) $rows->sum('failed'), 'value' => round((float) $rows->sum('order_value'), 2), 'collection' => round((float) $rows->sum('collection'), 2),
            'submitted' => round((float) $rows->sum('submitted'), 2), 'outstanding' => round((float) $rows->sum('collection') - (float) $rows->sum('submitted'), 2),
        ];
    }
}
