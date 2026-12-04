<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * A pair-count taken out of the live stock by the New Valance old-stock rule (shoe_quick). Wears the tenant scope like every shop-owned model; the
 * rule itself (App\Support\Shoe\OldStock, run from a console command with no shop) skips it explicitly and names its shop ids.
 */
class ShoeVoidedStock extends Model
{
    use BelongsToTenant;

    protected $table = 'shoe_voided_stock';

    protected $guarded = [];

    protected $casts = ['last_activity_at' => 'datetime', 'voided_at' => 'datetime', 'restored_at' => 'datetime', 'cost' => 'float', 'price' => 'float'];
}
