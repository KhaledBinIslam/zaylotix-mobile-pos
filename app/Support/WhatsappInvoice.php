<?php

namespace App\Support;

use App\Models\Sale;
use App\Models\Shop;
use App\Models\WhatsappCredential;
use Illuminate\Contracts\Encryption\DecryptException;

/**
 * A sale's memo as a WhatsApp Cloud API template message, sent from the
 * shop's connected business number instead of the cashier's own phone
 * (feature `whatsapp_api_invoice`).
 *
 * A customer who hasn't messaged the business first can only be reached with
 * a template approved by Meta, so the memo travels as that template's seven
 * body variables, in this order:
 *   {{1}} customer name  {{2}} shop name  {{3}} invoice no  {{4}} date
 *   {{5}} items          {{6}} total      {{7}} due
 */
class WhatsappInvoice
{
    /** Credentials a send can use, or null when the shop hasn't connected a number and named its invoice template. */
    public static function credentialsFor(int $shopId): ?array
    {
        $row = WhatsappCredential::withoutGlobalScopes()->where('shop_id', $shopId)->where('is_active', true)->first();
        if (! $row) {
            return null;
        }

        try {
            $credentials = $row->credentials;
        } catch (DecryptException) {
            return null;
        }

        return empty($credentials['invoice_template']) ? null : $credentials;
    }

    /** @return list<string> */
    public static function bodyParams(Sale $sale, Shop $shop): array
    {
        $sale->loadMissing(['items', 'customer', 'payments']);

        $money = fn ($n) => '৳'.number_format((float) round((float) $n));

        $items = $sale->items->map(function ($line) {
            $detail = $line->unit_label ?: $line->variant_label;

            return $line->product_name.($detail ? " ({$detail})" : '').' x'.($line->qty + 0);
        })->implode(', ');

        $paid = (float) $sale->payments->sum('amount');

        return array_map(self::clean(...), [
            $sale->customer?->name ?: 'Customer',
            $shop->name_en ?: $shop->name,
            $sale->invoice_no,
            $sale->date->format('d M Y'),
            $items,
            $money($sale->total),
            $money(max(0, (float) $sale->total - $paid)),
        ]);
    }

    /** Meta rejects a template variable that is empty or contains a newline, a tab or a run of spaces. */
    private static function clean(?string $value): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', (string) $value));

        return $value === '' ? '-' : mb_strimwidth($value, 0, 600, '…');
    }
}
