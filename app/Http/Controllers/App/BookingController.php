<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Support\Activity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * "অগ্রিম বুকিং" page (feature: advance_booking). A booking is an ordinary sale rung up at the counter with the advance as the
 * payment (see the create_bookings_table migration), so this controller only LISTS those sales, COLLECTS the rest through
 * PaymentController (the one place that moves due → cash, locked and snapshotted), and marks the booking handed over.
 */
class BookingController extends Controller
{
    public function index(Request $request)
    {
        $tab = $request->get('tab') === 'delivered' ? 'delivered' : 'open';

        $rows = Booking::with(['customer:id,name,phone', 'sale.items', 'sale.payments'])
            ->whereHas('sale') // a voided invoice drops out (Sale's own scope hides it)
            ->where('status', $tab === 'delivered' ? 'delivered' : 'open')
            ->orderByRaw($tab === 'open' ? 'expected_date IS NULL, expected_date ASC, id ASC' : 'delivered_at DESC')
            ->paginate(30)
            ->withQueryString();

        $today = now()->toDateString();
        $rows->getCollection()->transform(function (Booking $b) use ($today) {
            $total = (float) $b->sale->total;
            $balance = $b->balance();

            return [
                'id' => $b->id,
                'sale_id' => $b->sale_id,
                'invoice_no' => $b->sale->invoice_no,
                'customer' => ['id' => $b->customer->id, 'name' => $b->customer->name, 'phone' => $b->customer->phone],
                'items' => $b->sale->items->map(fn ($i) => trim($i->product_name.' '.($i->variant_label ? '('.$i->variant_label.')' : '').' ×'.rtrim(rtrim(number_format((float) $i->qty, 3, '.', ''), '0'), '.')))->all(),
                'total' => round($total, 2),
                'paid' => round($total - $balance, 2),
                'balance' => $balance,
                'expected_date' => $b->expected_date?->toDateString(),
                'overdue' => $b->status === 'open' && $b->expected_date && $b->expected_date->toDateString() < $today,
                'delivered_at' => $b->delivered_at?->format('d M, h:i A'),
                'booked_on' => $b->created_at?->format('d M'),
            ];
        });

        return Inertia::render('App/Bookings/Index', [
            'bookings' => $rows,
            'tab' => $tab,
            'openCount' => Booking::where('status', 'open')->whereHas('sale')->count(),
        ]);
    }

    /**
     * Takes (part of) the rest of the money for this booking. When that clears the balance the booking is handed over in the same
     * step and the browser goes straight to the invoice — "baki tk ta tule easily checkout hoye invoice ber hoy".
     */
    public function collect(Request $request, Booking $booking)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0'],
            'method' => ['nullable', 'in:cash,bkash,nagad,bank'],
            'client_uuid' => ['nullable', 'string', 'max:64'],
        ]);

        abort_unless($booking->status === 'open' && $booking->sale, 422, 'এই বুকিংটি আর খোলা নেই।');

        $amount = round((float) $data['amount'], 2);
        $balance = $booking->balance();
        if ($amount - $balance > 0.01) {
            throw ValidationException::withMessages(['amount' => 'বুকিংয়ে এত বাকি নেই। বাকি: ৳'.number_format($balance, 2)]);
        }

        DB::transaction(function () use ($request, $booking, $data, $amount) {
            if ($amount > 0.01) {
                // the single collection path: locked customer, due → cash/bank, snapshot row tagged to THIS invoice
                $request->merge(['amount' => $amount, 'method' => $data['method'] ?? 'cash', 'sale_id' => $booking->sale_id, 'client_uuid' => $data['client_uuid'] ?? null]);
                app(PaymentController::class)->store($request, $booking->customer);
            }

            $booking->unsetRelation('sale');
            $booking->load('sale.payments');
            if ($booking->balance() <= 0.01) {
                $booking->update(['status' => 'delivered', 'delivered_at' => now()]);
                Activity::log('booking.deliver', "{$booking->customer->name}-এর বুকিং ডেলিভারি হয়েছে ({$booking->sale->invoice_no})।", $booking);
            }
        });

        if ($booking->fresh()->status === 'delivered') {
            return redirect()->route('app.sales.show', $booking->sale_id)->with('success', 'বাকি টাকা নেওয়া হয়েছে — বুকিং ডেলিভারি সম্পন্ন। ইনভয়েস নিচে।');
        }

        return back()->with('success', 'টাকা নেওয়া হয়েছে। বুকিংয়ে এখনো বাকি আছে।');
    }

    /** The owner hands the article over while some money is still owed — the rest stays on the customer's due, the way any credit sale does. */
    public function deliverWithDue(Booking $booking)
    {
        abort_unless($booking->status === 'open' && $booking->sale, 422, 'এই বুকিংটি আর খোলা নেই।');

        $booking->update(['status' => 'delivered', 'delivered_at' => now()]);
        Activity::log('booking.deliver', "{$booking->customer->name}-এর বুকিং বাকি রেখে ডেলিভারি দেওয়া হয়েছে ({$booking->sale->invoice_no})।", $booking);

        return redirect()->route('app.sales.show', $booking->sale_id)->with('success', 'ডেলিভারি দেওয়া হয়েছে — বাকি টাকা কাস্টমারের বাকিতে থাকল।');
    }
}
