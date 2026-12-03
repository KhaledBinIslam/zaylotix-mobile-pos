<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** One payment made by a stock-in screen (cash, bank, or put on the supplier's account): see the migration for why it exists. */
class StockInPayment extends Model
{
    use BelongsToTenant;

    protected $fillable = ['shop_id', 'supplier_id', 'user_id', 'method', 'amount', 'date'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'date' => 'date:Y-m-d',
        ];
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }
}
