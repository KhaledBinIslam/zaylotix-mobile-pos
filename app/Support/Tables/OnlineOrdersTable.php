<?php

namespace App\Support\Tables;

use App\Models\Courier;
use App\Models\OnlineOrder;
use App\Models\SaleItem;
use App\Models\SalesChannel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Orders that came in through Facebook, the website, WhatsApp or a delivery app — with the rider, the delivery charge and whether the cash-on-delivery money has been handed in. */
class OnlineOrdersTable extends TableDefinition
{
    private const PAY_METHOD = '(select p.method from sale_payments p where p.sale_id = sales.id order by p.id limit 1)';

    public const STATUS = [
        'pending' => ['পেন্ডিং', 'amber'], 'confirmed' => ['নিশ্চিত', 'blue'], 'packed' => ['প্যাক হয়েছে', 'blue'], 'handed_to_courier' => ['রাইডারকে দেওয়া', 'blue'],
        'in_transit' => ['পথে', 'blue'], 'delivered' => ['ডেলিভারি হয়েছে', 'green'], 'failed' => ['ব্যর্থ', 'red'], 'returning' => ['ফেরত আসছে', 'amber'],
        'returned' => ['ফেরত', 'red'], 'cancelled' => ['বাতিল', 'gray'],
    ];

    public function key(): string
    {
        return 'online-orders';
    }

    public function title(): array
    {
        return ['bn' => 'অনলাইন অর্ডার', 'en' => 'Online orders'];
    }

    public function description(): array
    {
        return ['bn' => 'ফেসবুক, ওয়েবসাইট, হোয়াটসঅ্যাপ ও ডেলিভারি অ্যাপের অর্ডার — রাইডার ও টাকা জমার অবস্থাসহ', 'en' => 'Orders from every channel with rider and cash-on-delivery status'];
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

    public function columns(): array
    {
        return [
            ['key' => 'order', 'bn' => 'অর্ডার আইডি', 'en' => 'Order ID', 'type' => 'text', 'sort' => 'online_orders.id'],
            ['key' => 'date', 'bn' => 'তারিখ', 'en' => 'Date', 'type' => 'date', 'sort' => 'online_orders.created_at'],
            ['key' => 'channel', 'bn' => 'চ্যানেল', 'en' => 'Channel', 'type' => 'text', 'sort' => 'sales_channels.name'],
            ['key' => 'customer', 'bn' => 'কাস্টমার', 'en' => 'Customer', 'type' => 'text'],
            ['key' => 'items', 'bn' => 'আইটেম', 'en' => 'Items', 'type' => 'text'],
            ['key' => 'amount', 'bn' => 'অর্ডারের টাকা', 'en' => 'Order amount', 'type' => 'money', 'sort' => 'sales.total'],
            ['key' => 'delivery', 'bn' => 'ডেলিভারি চার্জ', 'en' => 'Delivery charge', 'type' => 'money', 'sort' => 'online_orders.delivery_charge'],
            ['key' => 'rider', 'bn' => 'রাইডার', 'en' => 'Rider', 'type' => 'text', 'sort' => 'couriers.name'],
            ['key' => 'payment', 'bn' => 'পেমেন্ট', 'en' => 'Payment method', 'type' => 'badge'],
            ['key' => 'status', 'bn' => 'অর্ডারের অবস্থা', 'en' => 'Order status', 'type' => 'badge', 'sort' => 'online_orders.status'],
            ['key' => 'cod', 'bn' => 'ক্যাশ জমা', 'en' => 'Cash handed in', 'type' => 'badge'],
        ];
    }

    public function query(array $shopIds, Request $request): Builder
    {
        return OnlineOrder::withoutGlobalScopes()->whereIn('online_orders.shop_id', $shopIds)
            ->leftJoin('sales_channels', 'sales_channels.id', '=', 'online_orders.channel_id')
            ->leftJoin('couriers', 'couriers.id', '=', 'online_orders.courier_id')
            ->leftJoin('sales', 'sales.id', '=', 'online_orders.sale_id')
            ->leftJoin('customers', 'customers.id', '=', 'sales.customer_id')
            ->select('online_orders.*', 'sales_channels.name as channel_name', 'couriers.name as rider_name', 'sales.total as order_amount', 'customers.name as customer_name', 'customers.phone as customer_phone')
            ->selectRaw(self::PAY_METHOD.' as pay_method');
    }

    public function searchable(): array
    {
        return ['online_orders.order_number', 'online_orders.external_reference', 'customers.name', 'customers.phone', 'couriers.name', 'sales_channels.name'];
    }

    public function dateColumn(): ?string
    {
        return 'online_orders.created_at';
    }

    public function defaultDays(): ?int
    {
        return 30;
    }

    public function filters(array $shopIds): array
    {
        $channels = SalesChannel::withoutGlobalScopes()->whereIn('shop_id', $shopIds)->orderBy('name')->get(['id', 'name']);
        $riders = Courier::withoutGlobalScopes()->whereIn('shop_id', $shopIds)->orderBy('name')->get(['id', 'name']);

        return [
            ['key' => 'channel', 'bn' => 'চ্যানেল', 'en' => 'Channel', 'options' => $channels->map(fn ($c) => ['value' => (string) $c->id, 'bn' => $c->name, 'en' => $c->name])->all()],
            ['key' => 'rider', 'bn' => 'রাইডার', 'en' => 'Rider', 'options' => $riders->map(fn ($c) => ['value' => (string) $c->id, 'bn' => $c->name, 'en' => $c->name])->all()],
            ['key' => 'status', 'bn' => 'অবস্থা', 'en' => 'Status', 'options' => collect(self::STATUS)->map(fn ($v, $k) => ['value' => $k, 'bn' => $v[0], 'en' => $k])->values()->all()],
            ['key' => 'payment', 'bn' => 'পেমেন্ট', 'en' => 'Payment', 'options' => [['value' => 'cod', 'bn' => 'ক্যাশ অন ডেলিভারি', 'en' => 'Cash on delivery'], ['value' => 'prepaid', 'bn' => 'অগ্রিম', 'en' => 'Prepaid']]],
            ['key' => 'cod', 'bn' => 'ক্যাশ জমা', 'en' => 'Cash handed in', 'options' => [['value' => 'pending', 'bn' => 'জমা বাকি', 'en' => 'Pending'], ['value' => 'settled', 'bn' => 'জমা হয়েছে', 'en' => 'Settled']]],
        ];
    }

    public function applyFilter(Builder $q, string $key, string $value, Request $request): void
    {
        match ($key) {
            'channel' => $q->where('online_orders.channel_id', (int) $value),
            'rider' => $q->where('online_orders.courier_id', (int) $value),
            'status' => $q->where('online_orders.status', $value),
            'payment' => $value === 'cod' ? $q->whereRaw(self::PAY_METHOD." = 'cod'") : $q->whereRaw('('.self::PAY_METHOD." <> 'cod' or ".self::PAY_METHOD.' is null)'),
            'cod' => $value === 'settled'
                ? $q->whereNotNull('online_orders.cod_settled_at')
                : $q->where('online_orders.status', 'delivered')->whereNull('online_orders.cod_settled_at')->where('online_orders.cod_amount', '>', 0),
            default => null,
        };
    }

    public function defaultSort(): array
    {
        return ['date', 'desc'];
    }

    public function rows(Collection $records, array $shopIds): array
    {
        $items = SaleItem::withoutGlobalScopes()->whereIn('sale_id', $records->pluck('sale_id')->filter())->orderBy('id')->get()->groupBy('sale_id');

        return $records->map(function ($o) use ($items) {
            $lines = $items->get($o->sale_id, collect());
            $names = $lines->pluck('product_name')->all();
            [$label, $badge] = self::STATUS[$o->status] ?? [$o->status, 'gray'];
            $cod = $o->pay_method === 'cod';
            $codState = match (true) {
                $o->cod_settled_at !== null => ['v' => 'জমা হয়েছে', 'badge' => 'green'],
                $o->status === 'delivered' && (float) $o->cod_amount > 0 => ['v' => 'জমা বাকি', 'badge' => 'amber'],
                default => ['v' => '—', 'badge' => 'gray'],
            };

            return [
                '_id' => $o->id,
                'order' => $o->order_number,
                'date' => substr((string) $o->created_at, 0, 16),
                'channel' => $o->channel_name ?: '—',
                'customer' => $o->customer_name ?: '—',
                'items' => implode(', ', array_slice($names, 0, 3)).(count($names) > 3 ? ' +'.(count($names) - 3) : ''),
                'amount' => (float) $o->order_amount,
                'delivery' => (float) $o->delivery_charge,
                'rider' => $o->rider_name ?: '—',
                'payment' => $cod ? ['v' => 'ক্যাশ অন ডেলিভারি', 'badge' => 'amber'] : ['v' => 'অগ্রিম ('.($o->pay_method ?: '—').')', 'badge' => 'green'],
                'status' => ['v' => $label, 'badge' => $badge],
                'cod' => $codState,
                '_details' => $lines->map(fn ($l) => ['name' => $l->product_name, 'qty' => (float) $l->qty, 'price' => (float) $l->price, 'total' => round((float) $l->qty * (float) $l->price, 2)])->values()->all(),
            ];
        })->all();
    }

    public function summary(Builder $filtered): array
    {
        $t = $this->aggregate($filtered, ['count(*) as n', 'coalesce(sum(sales.total), 0) as amount', 'coalesce(sum(online_orders.delivery_charge), 0) as delivery']);

        return ['order' => (int) $t->n.' অর্ডার', 'amount' => (float) $t->amount, 'delivery' => (float) $t->delivery];
    }
}
