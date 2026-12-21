<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class PaymentAccountEntry extends Model
{
    use BelongsToTenant;

    protected $fillable = ['shop_id', 'payment_account_id', 'direction', 'kind', 'amount', 'note', 'user_id', 'date'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'date' => 'date:Y-m-d'];
    }

    public function account()
    {
        return $this->belongsTo(PaymentAccount::class, 'payment_account_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
