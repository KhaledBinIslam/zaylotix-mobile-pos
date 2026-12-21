<?php

namespace App\Http\Requests\App;

use App\Support\Tenancy;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Log;

class CheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // gated by the `shop` + `subscription` middleware on the route
    }

    /**
     * A FormRequest's own validation failure (422) happens before the
     * controller ever runs, so it was invisible in the logs when an
     * offline-sync replay silently failed this way — see
     * PosController::checkout()'s own diagnostic logging for the matching
     * gap on the controller side. Only logs for an offline replay, never a
     * live checkout (those failures are visible to the cashier immediately,
     * no log needed).
     */
    protected function failedValidation(Validator $validator)
    {
        if ($this->boolean('offline_replay')) {
            Log::warning('Offline sync replay rejected: request validation failed', [
                'shop_id' => $this->input('shop_id'),
                'client_uuid' => $this->input('client_uuid'),
                'errors' => $validator->errors()->toArray(),
            ]);
        }

        parent::failedValidation($validator);
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1'],
            // Deliberately no exists:products,id here (removed as part of
            // the offline-sync "product not found" fix, docs/FIX_PLAN.md):
            // that check is table-wide, not tenant-scoped, so it never
            // actually protected against a cross-shop id anyway — it only
            // ever caught "doesn't exist ANYWHERE," which is now handled
            // far better in PosController::performCheckout() (barcode
            // fallback, then a named, individually-resolvable error per
            // item) than a blunt generic validation failure that gave the
            // offline-sync recovery flow nothing to work with.
            'items.*.product_id' => ['required', 'integer'],
            'items.*.product_unit_id' => ['nullable', 'integer', 'exists:product_units,id'],
            // a line is either a pack-unit conversion or a size/color
            // variant, never both — enforced in PosController::checkout
            // since a wildcard-to-wildcard wouldn't be expressible cleanly
            // as a single declarative rule here
            'items.*.product_variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            // Part 1 (source_lines) — which supplier/brand LOT this line
            // actually came from, either because the cashier scanned that
            // lot's own barcode or picked it from the tiny picker when
            // more than one lot's sell price differs. Optional: a shop
            // without the feature, or an item where it's unambiguous,
            // simply omits it and PosController resolves/validates
            // server-side exactly like every other field here.
            'items.*.product_source_id' => ['nullable', 'integer', 'exists:product_sources,id'],
            // optional — the specific unit's IMEI, typed/scanned at
            // checkout; resolved (not trusted) server-side against that
            // exact product's in-stock serials
            'items.*.imei' => ['nullable', 'string', 'max:100'],
            // whole numbers for a regular/pack-size/variant line, but a
            // weighed base-unit line (no product_unit_id/product_variant_id)
            // may be a fraction of a kg/litre — PosController::checkout
            // enforces the whole-number rule per-line since it needs the
            // product's own sold_by_weight flag to know which applies
            'items.*.qty' => ['required', 'numeric', 'min:0.001'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            // Baby Park: "stock na thakleo product sell korar bebosta" —
            // owner confirms selling a line past what's actually in stock
            // (stock is then allowed to go negative, same as any other
            // sale's math, so it's visible and correctable later instead of
            // silently clamped). PosController::checkout() strips this for
            // anyone who isn't the shop owner, so a cashier's session can
            // never set it just by sending the field.
            'items.*.allow_oversell' => ['sometimes', 'boolean'],
            // Diagnostic-only snapshot (see docs/FIX_PLAN.md's offline-sync
            // "product not found" fix) — never trusted for pricing/stock,
            // only used (a) to name the specific product in an error
            // message when its id can't be resolved, and (b) as a
            // same-shop fallback lookup by barcode when the id alone can't
            // be found (e.g. a stale offline queue entry). Optional so any
            // already-queued-but-not-yet-synced entry from before this
            // field existed still checks out exactly as before.
            'items.*.product_name' => ['nullable', 'string', 'max:255'],
            'items.*.product_barcode' => ['nullable', 'string', 'max:100'],
            'items.*.unit_label' => ['nullable', 'string', 'max:100'],
            'items.*.variant_label' => ['nullable', 'string', 'max:100'],
            // Diagnostic-only, same as the fields above — what the price
            // LOOKED like when the cart was built, shown on a stuck bill's
            // resolution screen so the cashier can see what was actually
            // being sold/charged. The real price is always resolved fresh
            // server-side in performCheckout(); this is never read there.
            'items.*.unit_price' => ['nullable', 'numeric'],
            // Which shop this cart was built under — set by the client from
            // its own current session at the moment checkout is attempted
            // (not the server's). Lets checkout() catch an offline sale
            // that's being replayed under a DIFFERENT shop than the one
            // that queued it (classic trigger: an admin reusing one
            // browser across impersonation sessions for different shops)
            // with a clear, specific error instead of a misleading generic
            // "product not found" for every line. Optional for the same
            // backward-compat reason as above.
            'shop_id' => ['nullable', 'integer'],
            'shop_name' => ['nullable', 'string', 'max:255'],
            // Set only by the offline-sync replay path (useOfflineSync.js's
            // trySync()), never by a live checkout — lets performCheckout()
            // allow resolving a soft-deleted product ONLY for a genuine
            // replay of a sale that was rung up before it was deleted,
            // never for a fresh/live attempt to sell something the shop
            // has since discontinued.
            'offline_replay' => ['nullable', 'boolean'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            // free/staff-meal sale — no payment collected at all, tracked
            // separately from a manual discount (see Reports::complimentaryReport())
            'complimentary' => ['nullable', 'boolean'],
            // Zero or more actual tender lines — e.g. [{method:cash,amount:300},
            // {method:bkash,amount:200}]. Whatever the total isn't covered by
            // these becomes the attached customer's due; an empty/absent
            // array means the whole sale goes on credit. The old single
            // `payment_mode` string is no longer accepted from the client —
            // the server derives the display value from what was tendered.
            'payments' => ['nullable', 'array'],
            // bank and card exist only for a shop with the pay_bank_card switch
            'payments.*.method' => ['required_with:payments', Tenancy::shop()?->hasFeature('pay_bank_card') ? 'in:cash,bkash,nagad,bank,card' : 'in:cash,bkash,nagad'],
            // the per-unit price the cashier charged when it is ABOVE the price (feature shoe_free_price; ignored for every other shop)
            'items.*.sell_price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'payments.*.amount' => ['required_with:payments', 'numeric', 'min:0.01'],
            // feature payment_accounts: which account the cashier picked for this tender line (the server checks it is this branch's, and falls back to the default)
            'payments.*.payment_account_id' => ['nullable', 'integer'],
            'customer_phone' => ['nullable', 'string', 'max:20'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            // SEAMAN: selling to a Party (feature: parties — see
            // PartyController's own docblock, "a party IS a customer") that
            // has no phone on file — resolved directly by id instead of the
            // phone lookup below, which a phoneless party could never match.
            // Tenant-scoped automatically via the Customer model's own
            // global scope, same as every other id lookup in this app.
            'customer_id' => ['nullable', 'integer'],
            // free-text prescription reference (doctor, medicine, dosage
            // note) — only meaningful for pharmacy-type shops with the
            // prescription_records feature, but harmless to accept from
            // anyone since it's just stored as-is on the sale
            'prescription_note' => ['nullable', 'string', 'max:1000'],
            'coupon_code' => ['nullable', 'string', 'max:50'],
            'redeem_points' => ['nullable', 'integer', 'min:0'],
            'quotation_id' => ['nullable', 'integer', 'exists:quotations,id'],
            // whole-sale toggle — every line in this cart prices at the
            // product's wholesale_price when set to 'wholesale' (falling
            // back to the normal price for any line whose product has no
            // wholesale_price of its own), never a per-line choice
            'sale_type' => ['nullable', 'in:retail,wholesale'],
            // client-generated idempotency key — see PosController::performCheckout()'s
            // matching check-or-return. Optional so any older cached frontend
            // build (before this uuid existed) still checks out fine; just
            // without replay protection until it reloads.
            'client_uuid' => ['nullable', 'uuid'],
            // New Valance (shoe_quick) only: the date/time a LATE-ENTERED sale is booked on ("Y-m-d H:i"). Absent in every normal checkout; for a shop
            // without the switch PosController::performCheckout never reads it, so sending it changes nothing there.
            'sold_at' => ['nullable', 'date'],
            // advance_booking shops only: this bill is an ADVANCE BOOKING — the advance is the tendered payment, the rest stays as the
            // customer's due, and the sale is tagged so it shows on the Bookings page until it is handed over. Ignored by every other shop.
            'booking' => ['nullable', 'boolean'],
            'booking_date' => ['nullable', 'date'],
        ];
    }
}
