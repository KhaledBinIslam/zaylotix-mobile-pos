<?php

namespace App\Support;

use App\Models\Product;
use Illuminate\Validation\ValidationException;

/**
 * Turns "what the customer picked" (a size and some add-ons) into the line's price and its printed label — the one place that
 * does it, used by the cashier's order screen and the customer's QR menu alike. The price ALWAYS comes from the dish's own
 * definition (Product::menu_variations / menu_addons), never from what the screen sent, so a tampered request cannot change it.
 *
 * A size (variation) carries the dish's full price for that size; an add-on is an extra amount on top. A dish that defines sizes
 * must be ordered with one of them. A dish without options is just its normal price and no label.
 */
class MenuOptions
{
    /** @return array{price: float, label: ?string} */
    public static function resolve(Product $product, ?string $variation, array $addons): array
    {
        $sizes = collect($product->menu_variations ?? []);
        $extras = collect($product->menu_addons ?? []);
        $price = (float) $product->price;
        $label = [];

        if ($sizes->isNotEmpty()) {
            if (blank($variation)) {
                throw ValidationException::withMessages(['variation' => "{$product->name}: সাইজ বেছে নিন।"]);
            }
            $size = $sizes->first(fn ($s) => mb_strtolower(trim($s['name'])) === mb_strtolower(trim($variation)));
            if (! $size) {
                throw ValidationException::withMessages(['variation' => "{$product->name}: \"{$variation}\" নামে কোনো সাইজ নেই।"]);
            }
            $price = (float) $size['price'];
            $label[] = $size['name'];
        } elseif (filled($variation)) {
            throw ValidationException::withMessages(['variation' => "{$product->name}-এর কোনো সাইজ নেই।"]);
        }

        $seen = [];
        foreach ($addons as $name) {
            $extra = $extras->first(fn ($a) => mb_strtolower(trim($a['name'])) === mb_strtolower(trim((string) $name)));
            if (! $extra) {
                throw ValidationException::withMessages(['addons' => "{$product->name}: \"{$name}\" নামে কোনো অ্যাড-অন নেই।"]);
            }
            if (isset($seen[$extra['name']])) {
                continue; // the same add-on twice in one request counts once
            }
            $seen[$extra['name']] = true;
            $price += (float) $extra['price'];
            $label[] = '+ '.$extra['name'];
        }

        return ['price' => round($price, 2), 'label' => $label ? implode(' ', $label) : null];
    }

    /** does this dish ask for a choice before it can be added? */
    public static function hasOptions(Product $product): bool
    {
        return ! empty($product->menu_variations) || ! empty($product->menu_addons);
    }
}
