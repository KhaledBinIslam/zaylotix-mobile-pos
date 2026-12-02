<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** One write-off of an ingredient (spoiled, expired, spilled …): what was lost, at the cost it had that day. It reduces net profit (see Reports). */
class IngredientWaste extends Model
{
    use BelongsToTenant;

    public const REASONS = ['spoiled', 'expired', 'spilled', 'other'];

    /** the reasons in plain words (the same words the screens use) */
    public static function reasonLabel(string $reason): string
    {
        return ['spoiled' => 'নষ্ট হয়েছে', 'expired' => 'মেয়াদ শেষ', 'spilled' => 'পড়ে / ফেলে গেছে', 'other' => 'অন্য কারণ'][$reason] ?? $reason;
    }

    protected $fillable = ['shop_id', 'ingredient_id', 'user_id', 'ingredient_name', 'unit', 'reason', 'qty', 'unit_cost', 'loss', 'note', 'date'];

    protected function casts(): array
    {
        return [
            'qty' => 'decimal:3',
            'unit_cost' => 'decimal:2',
            'loss' => 'decimal:2',
            'date' => 'date:Y-m-d',
        ];
    }

    public function ingredient()
    {
        return $this->belongsTo(Ingredient::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
