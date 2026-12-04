<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** One restock (shoe_quick): which product, which colour x size pairs, by whom. Wears the tenant scope; the business-wide reads (both counters + head office) skip it explicitly. */
class ShoeRestockLog extends Model
{
    use BelongsToTenant;

    protected $table = 'shoe_restock_logs';

    protected $guarded = [];

    protected $casts = ['pattern' => 'array'];
}
