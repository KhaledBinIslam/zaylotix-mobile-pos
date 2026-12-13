<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** The shop's rate per vori for one metal and grade. */
class JewelleryRate extends Model
{
    use BelongsToTenant;

    protected $fillable = ['shop_id', 'metal', 'grade', 'rate_per_vori'];

    protected function casts(): array
    {
        return ['rate_per_vori' => 'float'];
    }
}
