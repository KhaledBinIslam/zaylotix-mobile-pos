<?php

namespace App\Support\Tables;

use App\Models\TableOrder;
use App\Models\TableOrderItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Kitchen tickets: one row per table order with its food, when it came in, how long it took and where the kitchen is with it. */
class KitchenOrdersTable extends TableDefinition
{
    private const LINES = '(select count(*) from table_order_items i where i.table_order_id = table_orders.id)';

    private const COOKED = '(select count(*) from table_order_items i where i.table_order_id = table_orders.id and i.cooked_at is not null)';

    /** lines the kitchen has started on (accepted or preparing) but not finished */
    private const ACCEPTED = '(select count(*) from table_order_items i where i.table_order_id = table_orders.id and i.cooked_at is null and i.accepted_at is not null and i.preparing_at is null)';

    private const PREPARING = '(select count(*) from table_order_items i where i.table_order_id = table_orders.id and i.cooked_at is null and i.preparing_at is not null)';

    public function key(): string
    {
        return 'kitchen-orders';
    }

    public function title(): array
    {
        return ['bn' => 'কিচেন অর্ডার (KOT)', 'en' => 'Kitchen orders (KOT)'];
    }

    public function description(): array
    {
        return ['bn' => 'প্রতিটি টেবিল অর্ডার: কী কী খাবার, কখন এসেছে, রান্না হতে কত সময় লেগেছে', 'en' => 'Every table order with food, time received and preparation time'];
    }

    public function group(): string
    {
        return 'kitchen';
    }

    public function permission(): ?string
    {
        return 'pos';
    }

    public function feature(): ?string
    {
        return 'restaurant_tables';
    }

    public function columns(): array
    {
        return [
            ['key' => 'kot', 'bn' => 'KOT নম্বর', 'en' => 'KOT number', 'type' => 'text', 'sort' => 'table_orders.id'],
            ['key' => 'order', 'bn' => 'ইনভয়েস', 'en' => 'Order number', 'type' => 'text'],
            ['key' => 'table', 'bn' => 'টেবিল', 'en' => 'Table', 'type' => 'text', 'sort' => 'restaurant_tables.name'],
            ['key' => 'items', 'bn' => 'খাবার', 'en' => 'Food items', 'type' => 'text'],
            ['key' => 'time', 'bn' => 'অর্ডারের সময়', 'en' => 'Order time', 'type' => 'date', 'sort' => 'table_orders.opened_at'],
            ['key' => 'prep', 'bn' => 'রান্নার সময়', 'en' => 'Preparation time', 'type' => 'text'],
            ['key' => 'kitchen', 'bn' => 'কিচেনের অবস্থা', 'en' => 'Kitchen status', 'type' => 'badge'],
            ['key' => 'order_status', 'bn' => 'অর্ডারের অবস্থা', 'en' => 'Order status', 'type' => 'badge', 'sort' => 'table_orders.status'],
            ['key' => 'actions', 'bn' => 'অ্যাকশন', 'en' => 'Actions', 'type' => 'actions'],
        ];
    }

    public function query(array $shopIds, Request $request): Builder
    {
        return TableOrder::withoutGlobalScopes()->whereIn('table_orders.shop_id', $shopIds)
            ->leftJoin('restaurant_tables', 'restaurant_tables.id', '=', 'table_orders.restaurant_table_id')
            ->leftJoin('sales', 'sales.id', '=', 'table_orders.sale_id')
            ->select('table_orders.*', 'restaurant_tables.name as table_name', 'sales.invoice_no as invoice_no')
            ->selectRaw(self::LINES.' as line_count')->selectRaw(self::COOKED.' as cooked_count')
            ->selectRaw(self::ACCEPTED.' as accepted_count')->selectRaw(self::PREPARING.' as preparing_count');
    }

    public function searchable(): array
    {
        return ['restaurant_tables.name', 'sales.invoice_no', 'table_orders.customer_name'];
    }

    public function search(Builder $q, string $term): void
    {
        $like = '%'.addcslashes($term, '%_\\').'%';
        $q->where(function ($w) use ($like) {
            foreach ($this->searchable() as $c) {
                $w->orWhereRaw("{$c} LIKE ?", [$like]);
            }
            $w->orWhereRaw('exists (select 1 from table_order_items i where i.table_order_id = table_orders.id and i.product_name LIKE ?)', [$like]);
            if (ctype_digit(ltrim($like, '%')) || preg_match('/^%?KOT-?(\d+)%?$/i', $like, $m)) {
                $w->orWhere('table_orders.id', (int) preg_replace('/\D/', '', $like));
            }
        });
    }

    public function dateColumn(): ?string
    {
        return 'table_orders.opened_at';
    }

    public function defaultDays(): ?int
    {
        return 7;
    }

    public function filters(array $shopIds): array
    {
        return [
            ['key' => 'kitchen', 'bn' => 'কিচেনের অবস্থা', 'en' => 'Kitchen status', 'options' => [['value' => 'pending', 'bn' => 'অপেক্ষমাণ', 'en' => 'New'], ['value' => 'accepted', 'bn' => 'গৃহীত', 'en' => 'Accepted'], ['value' => 'cooking', 'bn' => 'রান্না চলছে', 'en' => 'Preparing'], ['value' => 'ready', 'bn' => 'প্রস্তুত', 'en' => 'Ready']]],
            ['key' => 'source', 'bn' => 'কে দিয়েছে', 'en' => 'Source', 'options' => [['value' => 'qr', 'bn' => 'কাস্টমার (QR)', 'en' => 'Customer QR'], ['value' => 'staff', 'bn' => 'স্টাফ', 'en' => 'Staff']]],
            ['key' => 'order_status', 'bn' => 'অর্ডারের অবস্থা', 'en' => 'Order status', 'options' => [['value' => 'open', 'bn' => 'চলছে', 'en' => 'Open'], ['value' => 'billed', 'bn' => 'বিল হয়েছে', 'en' => 'Billed'], ['value' => 'cancelled', 'bn' => 'বাতিল', 'en' => 'Cancelled']]],
        ];
    }

    public function applyFilter(Builder $q, string $key, string $value, Request $request): void
    {
        match ($key) {
            'kitchen' => match ($value) {
                'pending' => $q->whereRaw(self::LINES.' > 0 and '.self::COOKED.' = 0 and '.self::ACCEPTED.' = 0 and '.self::PREPARING.' = 0'),
                'accepted' => $q->whereRaw(self::ACCEPTED.' > 0 and '.self::PREPARING.' = 0 and '.self::COOKED.' < '.self::LINES),
                'cooking' => $q->whereRaw('('.self::PREPARING.' > 0 or ('.self::COOKED.' > 0 and '.self::COOKED.' < '.self::LINES.'))'),
                'ready' => $q->whereRaw(self::LINES.' > 0 and '.self::COOKED.' = '.self::LINES),
                default => null,
            },
            'source' => $value === 'qr'
                ? $q->whereRaw("exists (select 1 from table_order_items i where i.table_order_id = table_orders.id and i.source = 'qr')")
                : $q->whereRaw("not exists (select 1 from table_order_items i where i.table_order_id = table_orders.id and i.source = 'qr')"),
            'order_status' => $q->where('table_orders.status', $value),
            default => null,
        };
    }

    public function defaultSort(): array
    {
        return ['time', 'desc'];
    }

    public function rows(Collection $records, array $shopIds): array
    {
        $lines = TableOrderItem::withoutGlobalScopes()->whereIn('table_order_id', $records->pluck('id'))->orderBy('id')->get()->groupBy('table_order_id');
        $status = ['open' => ['চলছে', 'blue'], 'billed' => ['বিল হয়েছে', 'green'], 'cancelled' => ['বাতিল', 'gray']];

        return $records->map(function ($o) use ($lines, $status) {
            $items = $lines->get($o->id, collect());
            $names = $items->map(fn ($i) => $i->qty.'× '.$i->product_name)->all();
            $kitchen = match (true) {
                (int) $o->line_count === 0 => ['v' => '—', 'badge' => 'gray'],
                (int) $o->cooked_count === (int) $o->line_count => ['v' => 'প্রস্তুত', 'badge' => 'green'],
                (int) $o->preparing_count > 0 || (int) $o->cooked_count > 0 => ['v' => 'রান্না চলছে', 'badge' => 'blue'],
                (int) $o->accepted_count > 0 => ['v' => 'গৃহীত', 'badge' => 'blue'],
                default => ['v' => 'অপেক্ষমাণ', 'badge' => 'amber'],
            };
            $prep = '—';
            if ((int) $o->line_count > 0 && (int) $o->cooked_count === (int) $o->line_count) {
                $first = $items->min('created_at');
                $last = $items->max('cooked_at');
                if ($first && $last) {
                    $prep = max(0, (int) round(\Carbon\Carbon::parse($first)->diffInMinutes(\Carbon\Carbon::parse($last), false))).' মিনিট';
                }
            }
            [$sl, $sb] = $status[$o->status] ?? [$o->status, 'gray'];

            return [
                '_id' => $o->id,
                'kot' => 'KOT-'.$o->id,
                'order' => $o->invoice_no ?: '—',
                'table' => $o->table_name ?: ($o->order_source === 'takeaway' ? 'টেকঅ্যাওয়ে' : '—'),
                'items' => implode(', ', array_slice($names, 0, 4)).(count($names) > 4 ? ' +'.(count($names) - 4) : '').($items->contains('source', 'qr') ? ' 📱' : ''),
                'time' => substr((string) $o->opened_at, 0, 16),
                'prep' => $prep,
                'kitchen' => $kitchen,
                'order_status' => ['v' => $sl, 'badge' => $sb],
                'actions' => $o->status === 'open' ? [['bn' => 'খুলুন', 'en' => 'Open', 'href' => route('app.restaurant.orders.show', $o->id)]] : [],
                '_details' => $items->map(fn ($i) => ['name' => $i->product_name.($i->source === 'qr' ? ' (QR)' : ''), 'qty' => (float) $i->qty, 'price' => (float) $i->price, 'total' => round((float) $i->qty * (float) $i->price, 2)])->values()->all(),
            ];
        })->all();
    }

    public function summary(Builder $filtered): array
    {
        $t = $this->aggregate($filtered, ['count(*) as n']);

        return ['kot' => (int) $t->n.' টি'];
    }
}
