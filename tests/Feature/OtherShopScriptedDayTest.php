<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Support\Reports;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\Phase3Fixture;
use Tests\TestCase;

/**
 * Isolation proof for the New Valance work (and a guard for every later shop-specific work): ONE scripted day on an ORDINARY shop — a sale with a
 * discount, a return, a restock, a void, a report range and the barcode-label screen — and every raw database row it leaves behind, every figure the
 * report gives and the label screen's data, written down and compared with a golden file that was recorded on the code BEFORE the New Valance work.
 * If new code ever changes anything for a shop that does not have its switch, this test fails by name.
 *
 * Record the golden file (only on code you trust): GOLDEN=write php artisan test --filter=OtherShopScriptedDay
 */
class OtherShopScriptedDayTest extends TestCase
{
    use Phase3Fixture, RefreshDatabase;

    private const GOLDEN = __DIR__.'/golden/other_shop_scripted_day.json';

    /** every table a day of trading touches, for this shop, minus the values that are the clock by nature */
    private function rows(): array
    {
        $id = $this->shop->id;
        $volatile = ['created_at', 'updated_at', 'time', 'deleted_at', 'voided_at', 'password', 'remember_token', 'client_uuid', 'email_verified_at', 'last_login_at'];
        $norm = function ($row) use ($volatile) {
            $out = [];
            foreach ((array) $row as $k => $v) {
                if (in_array($k, $volatile, true)) {
                    $out[$k] = $v === null ? null : 'set';

                    continue;
                }
                $out[$k] = $v;
            }

            return $out;
        };
        $t = fn (string $table, string $col = 'shop_id', bool $soft = false) => DB::table($table)->where($col, $id)->orderBy('id')->get()->map($norm)->all();

        return [
            'shop' => $norm(DB::table('shops')->where('id', $id)->first()),
            'products' => $t('products'),
            'product_variants' => $t('product_variants'),
            'sales' => $t('sales'),
            'sale_items' => DB::table('sale_items')->whereIn('sale_id', DB::table('sales')->where('shop_id', $id)->pluck('id'))->orderBy('id')->get()->map($norm)->all(),
            'sale_payments' => DB::table('sale_payments')->whereIn('sale_id', DB::table('sales')->where('shop_id', $id)->pluck('id'))->orderBy('id')->get()->map($norm)->all(),
            'sales_returns' => $t('returns'),
            'stock_intakes' => $t('stock_intakes'),
            'customers' => $t('customers'),
            'activity_logs' => collect($t('activity_logs'))->map(fn ($r) => ['action' => $r['action'], 'description' => $r['description']])->all(),
        ];
    }

    public function test_a_scripted_day_on_an_ordinary_shop_is_byte_for_byte_what_it_was_before_the_valance_work(): void
    {
        $this->p3Boot(['reports', 'barcode_printing', 'activity_log', 'expenses']);
        $today = now()->toDateString();

        $product = $this->p3Product('Gents Shoe', 700, 1475, 0);
        $black = $this->p3Variant($product, '41', 6, ['color' => 'Black', 'barcode' => 'ZV9001']);
        $brown = $this->p3Variant($product, '42', 4, ['color' => 'Brown', 'barcode' => 'ZV9002']);
        $customer = $this->p3Customer('01712345678');

        // a sale with a line discount (975 off two pairs of black 41 and one brown 42 sold at the list price)
        $sale1 = $this->p3Sell([
            ['product_id' => $product->id, 'product_variant_id' => $black->id, 'qty' => 2, 'discount' => 475],
            ['product_id' => $product->id, 'product_variant_id' => $brown->id, 'qty' => 1],
        ], [['method' => 'cash', 'amount' => 2950 - 475 + 1475]], ['customer_id' => $customer->id]);

        // a second sale, which is then voided
        $sale2 = $this->p3Sell([['product_id' => $product->id, 'product_variant_id' => $black->id, 'qty' => 1]], [['method' => 'cash', 'amount' => 1475]]);
        $this->p3Void($sale2, 'wrong entry')->assertStatus(302);

        // a return of one pair from the first sale
        $this->p3Return($sale1, [['sale_item_id' => $this->p3ItemId($sale1, 0), 'qty' => 1, 'condition' => 'resalable']])->assertOk();

        // a restock of the brown 42 (+5 pairs at a new cost)
        $this->p3As()->post(route('app.productVariants.stockIn', $brown->id), ['qty' => 5, 'cost' => 720])->assertSessionHasNoErrors();

        Tenancy::clear();
        Tenancy::set($this->shop->id);
        $report = Reports::rangeStats($today, $today);
        $khata = Reports::dailyKhata([$this->shop->id], $today, $today);

        // the label screen's data (what the page receives)
        $labelProps = [];
        $this->p3As()->get('/app/barcode-labels')->assertOk()->assertInertia(function ($page) use (&$labelProps) {
            $labelProps = $page->toArray()['props'];
        });
        $norm = fn ($v) => json_decode(json_encode($v, JSON_UNESCAPED_UNICODE), true);
        unset($labelProps['csrf_token'], $labelProps['assetVersion']);
        // shared on every page since the WhatsApp memo work; for a shop without that switch it must be off
        $this->assertFalse($labelProps['whatsappInvoiceApi']);
        unset($labelProps['whatsappInvoiceApi']);

        $snapshot = [
            'rows' => $this->rows(),
            'report' => $norm(array_map(fn ($v) => is_float($v) ? round($v, 4) : $v, array_filter($report, 'is_scalar'))),
            'khata_totals' => $norm($khata['totals']),
            'label_props' => $norm($labelProps),
            'features' => $this->shop->fresh()->featureKeys()->sort()->values()->all(),
        ];
        $json = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        // what a test run makes up by itself (random shop name and phone) and the clock, said in one fixed word each
        $json = preg_replace(['/Test Shop [0-9a-f]+/', '/\b01\d{9}\b/', '/\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?Z/', '/\d{4}-\d{2}-\d{2}/', '/\b\d{2}:\d{2}:\d{2}\b/'], ['SHOP', 'PHONE', 'TIMESTAMP', 'DATE', 'TIME'], $json);

        if (getenv('GOLDEN') === 'write') {
            @mkdir(dirname(self::GOLDEN), 0777, true);
            file_put_contents(self::GOLDEN, $json);
            $this->markTestSkipped('golden file written: '.self::GOLDEN);
        }

        $this->assertFileExists(self::GOLDEN, 'record the golden file first (GOLDEN=write) on trusted code');
        $this->assertSame(
            json_decode(file_get_contents(self::GOLDEN), true),
            json_decode($json, true),
            'an ordinary shop\'s scripted day changed — something shop-specific leaked into the shared code'
        );
    }
}
