<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Tags a sale as an advance booking — see the create_bookings_table migration for why this holds no money of its own.
 * The sale relation goes through Sale's 'active' scope, so a booking whose invoice was voided simply has no sale
 * (the list hides it; the advance came back to the customer as store credit through SaleReversal).
 */
class Booking extends Model
{
    use BelongsToTenant;

    protected $fillable = ['shop_id', 'sale_id', 'customer_id', 'expected_date', 'status', 'delivered_at', 'note', 'user_id'];

    protected function casts(): array
    {
        return ['expected_date' => 'date', 'delivered_at' => 'datetime'];
    }

    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    /** what the customer still owes on THIS invoice: the bill, less what was paid at the counter, less every later collection tagged to it */
    public function balance(): float
    {
        $sale = $this->sale;
        if (! $sale) {
            return 0.0;
        }
        $atCounter = (float) $sale->payments->sum('amount');
        $later = (float) Payment::where('sale_id', $sale->id)->sum('amount');

        return max(0.0, round((float) $sale->total - $atCounter - $later, 2));
    }
}
