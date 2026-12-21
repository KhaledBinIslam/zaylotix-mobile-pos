<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** feature payment_accounts — one place money is received into (a branch's cash drawer, one bKash number, one bank account...). */
class PaymentAccount extends Model
{
    use BelongsToTenant;

    public const METHODS = ['cash' => 'ক্যাশ', 'bkash' => 'বিকাশ', 'nagad' => 'নগদ', 'bank' => 'ব্যাংক', 'card' => 'কার্ড'];

    protected $fillable = ['shop_id', 'method', 'name', 'number', 'sort_order', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function entries()
    {
        return $this->hasMany(PaymentAccountEntry::class);
    }
}
