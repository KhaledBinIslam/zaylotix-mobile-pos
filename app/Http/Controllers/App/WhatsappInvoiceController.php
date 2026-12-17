<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Models\Shop;
use App\Support\WhatsappCloudApi;
use App\Support\WhatsappInvoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** Sends one sale's memo to its customer from the shop's connected WhatsApp Business number — see WhatsappInvoice. */
class WhatsappInvoiceController extends Controller
{
    public function send(Request $request, Sale $sale)
    {
        $this->authorize('view', $sale);

        $user = $request->user('web');
        abort_unless($user->hasPermission('pos') || $user->hasPermission('sales_history'), 403);

        $credentials = WhatsappInvoice::credentialsFor($sale->shop_id);
        if (! $credentials) {
            return response()->json(['message' => 'এই শপে WhatsApp Business নম্বর বা invoice template যুক্ত করা নেই।'], 422);
        }

        $phone = $sale->customer?->phone;
        if (! $phone) {
            return response()->json(['message' => 'এই বিলে কাস্টমারের মোবাইল নম্বর নেই।'], 422);
        }

        // every send is billed by Meta and lands on a customer's phone — a double tap must not send twice
        $lock = "whatsapp-invoice:{$sale->id}";
        if (! Cache::add($lock, 1, 30)) {
            return response()->json(['message' => 'এই বিল এইমাত্র পাঠানো হয়েছে।'], 429);
        }

        $shop = Shop::withoutGlobalScopes()->findOrFail($sale->shop_id);
        $result = (new WhatsappCloudApi)->sendTemplate(
            $credentials,
            $phone,
            $credentials['invoice_template'],
            ($credentials['invoice_language'] ?? null) ?: 'en',
            WhatsappInvoice::bodyParams($sale, $shop),
        );

        if (! $result['ok']) {
            Cache::forget($lock);

            return response()->json(['message' => $result['error']], 422);
        }

        return response()->json(['ok' => true]);
    }
}
