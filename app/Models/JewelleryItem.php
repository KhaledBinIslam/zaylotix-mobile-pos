<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** What a gold/silver product's price is made of — see the create_jewellery_tables migration. */
class JewelleryItem extends Model
{
    use BelongsToTenant;

    protected $fillable = ['shop_id', 'product_id', 'title', 'code', 'metal', 'grade', 'weight_points', 'making_charge', 'stone_charge'];

    protected function casts(): array
    {
        return ['weight_points' => 'integer', 'making_charge' => 'float', 'stone_charge' => 'float'];
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
