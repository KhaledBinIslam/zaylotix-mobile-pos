<?php

namespace App\Support;

use App\Models\JewelleryItem;
use App\Models\JewelleryRate;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Every write to a gold/silver piece goes through here (the page and the demo command alike). Works on the CURRENT shop
 * (Tenancy). A piece is a normal product; its price is weight x the day's rate + making + stone.
 */
class Jewellery
{
    /** @return array<string,float> "metal.grade" => rate per vori */
    public static function rates(): array
    {
        return JewelleryRate::all()->mapWithKeys(fn ($r) => [$r->metal.'.'.$r->grade => (float) $r->rate_per_vori])->all();
    }

    public static function productName(string $title, string $code, string $metal, string $grade, int $points): string
    {
        return $title.' '.$code.' ('.GoldWeight::gradeLabel($metal, $grade).' · '.GoldWeight::label($points).')';
    }

    /**
     * Save the given rates (blank / zero rows are left as they were) and reprice every piece of those grades.
     *
     * @param  array<int,array{metal:string,grade:string,rate:mixed}>  $rows
     * @return int how many products got a new price
     */
    public static function saveRates(array $rows): int
    {
        return DB::transaction(function () use ($rows) {
            $changed = 0;
            foreach ($rows as $row) {
                $rate = (float) ($row['rate'] ?? 0);
                if ($rate <= 0) {
                    continue;
                }
                JewelleryRate::updateOrCreate(['shop_id' => Tenancy::id(), 'metal' => $row['metal'], 'grade' => $row['grade']], ['rate_per_vori' => $rate]);

                JewelleryItem::where('metal', $row['metal'])->where('grade', $row['grade'])->with('product')->chunkById(200, function ($items) use ($rate, &$changed) {
                    foreach ($items as $item) {
                        $price = GoldWeight::price($item->weight_points, $rate, $item->making_charge, $item->stone_charge);
                        if ($item->product && round((float) $item->product->price, 2) !== $price) {
                            $item->product->update(['price' => $price]);
                            $changed++;
                        }
                    }
                });
            }

            return $changed;
        });
    }

    /** the next free "JW-1001" style code of this shop — barcodes of deleted pieces are never reused */
    public static function nextCode(): string
    {
        $n = 1000 + JewelleryItem::count();
        do {
            $code = 'JW-'.(++$n);
        } while (JewelleryItem::where('code', $code)->exists() || Product::withTrashed()->where('barcode', $code)->exists());

        return $code;
    }

    private static function rateFor(string $metal, string $grade): float
    {
        $rate = (float) JewelleryRate::where('metal', $metal)->where('grade', $grade)->value('rate_per_vori');
        if ($rate <= 0) {
            throw ValidationException::withMessages(['grade' => 'আগে '.GoldWeight::gradeLabel($metal, $grade).'-এর আজকের দর লিখে সেভ করুন।']);
        }

        return $rate;
    }

    /** a new design in stock: the product (price worked out from today's rate) and its jewellery row */
    public static function add(array $d): JewelleryItem
    {
        return DB::transaction(function () use ($d) {
            $rate = self::rateFor($d['metal'], $d['grade']);
            $points = (int) $d['weight_points'];
            $making = (float) ($d['making_charge'] ?? 0);
            $stone = (float) ($d['stone_charge'] ?? 0);
            $code = self::nextCode();
            // what the shop paid: typed, or else the metal and stones at today's rate (making is the shop's own earning)
            $cost = ($d['cost'] ?? null) !== null && $d['cost'] !== '' ? (float) $d['cost'] : GoldWeight::price($points, $rate, 0, $stone);
            $qty = (int) ($d['qty'] ?? 1);

            $product = Product::create([
                'name' => self::productName($d['title'], $code, $d['metal'], $d['grade'], $points),
                'name_en' => self::productName($d['title'], $code, $d['metal'], $d['grade'], $points),
                'emoji' => $d['emoji'] ?? '💍',
                'category_id' => $d['category_id'] ?? null,
                'unit_id' => $d['unit_id'] ?? null,
                'barcode' => $code,
                'cost' => $cost,
                'price' => GoldWeight::price($points, $rate, $making, $stone),
                'stock' => $qty,
            ]);
            if ($qty > 0) {
                IntakeLedger::record($product, null, (float) $qty, $cost, 'product_create');
            }

            return JewelleryItem::create([
                'product_id' => $product->id, 'title' => $d['title'], 'code' => $code, 'metal' => $d['metal'], 'grade' => $d['grade'],
                'weight_points' => $points, 'making_charge' => $making, 'stone_charge' => $stone,
            ]);
        });
    }

    /** a corrected weight / charge / name: the product's name and price follow. Stock is changed from the Stock screen, not here. */
    public static function edit(JewelleryItem $item, array $d): JewelleryItem
    {
        return DB::transaction(function () use ($item, $d) {
            $rate = self::rateFor($item->metal, $item->grade);
            $item->fill([
                'title' => $d['title'],
                'weight_points' => (int) $d['weight_points'],
                'making_charge' => (float) ($d['making_charge'] ?? 0),
                'stone_charge' => (float) ($d['stone_charge'] ?? 0),
            ])->save();
            $name = self::productName($item->title, $item->code, $item->metal, $item->grade, $item->weight_points);
            $item->product?->update([
                'name' => $name, 'name_en' => $name,
                'price' => GoldWeight::price($item->weight_points, $rate, $item->making_charge, $item->stone_charge),
            ]);

            return $item;
        });
    }
}
