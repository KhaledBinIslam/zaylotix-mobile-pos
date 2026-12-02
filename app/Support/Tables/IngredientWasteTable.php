<?php

namespace App\Support\Tables;

use App\Models\IngredientWaste;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Every ingredient a restaurant threw away — what, how much, why, at what cost per unit and so what it lost. The total is the
 * "Ingredient wastage" line of the Profit & Loss for the same period (it reduces net profit).
 */
class IngredientWasteTable extends TableDefinition
{
    public function key(): string
    {
        return 'ingredient-waste';
    }

    public function title(): array
    {
        return ['bn' => 'নষ্ট হওয়া কাঁচামাল', 'en' => 'Ingredient wastage'];
    }

    public function description(): array
    {
        return ['bn' => 'কোন উপাদান কতটা নষ্ট হয়েছে, কেন, কত টাকার ক্ষতি — এই ক্ষতি নিট লাভ থেকে বাদ যায়', 'en' => 'What was thrown away, how much, why and what it cost — this loss comes off net profit'];
    }

    public function group(): string
    {
        return 'kitchen';
    }

    public function permission(): ?string
    {
        return 'stock';
    }

    public function feature(): ?string
    {
        return 'ingredient_tracking';
    }

    public function columns(): array
    {
        return [
            ['key' => 'date', 'bn' => 'তারিখ', 'en' => 'Date', 'type' => 'date', 'sort' => 'ingredient_wastes.date'],
            ['key' => 'ref', 'bn' => 'আইডি', 'en' => 'ID', 'type' => 'text', 'sort' => 'ingredient_wastes.id'],
            ['key' => 'ingredient', 'bn' => 'উপাদান', 'en' => 'Ingredient', 'type' => 'text', 'sort' => 'ingredient_wastes.ingredient_name'],
            ['key' => 'reason', 'bn' => 'কারণ', 'en' => 'Reason', 'type' => 'badge', 'sort' => 'ingredient_wastes.reason'],
            ['key' => 'qty', 'bn' => 'পরিমাণ', 'en' => 'Quantity', 'type' => 'number', 'sort' => 'ingredient_wastes.qty'],
            ['key' => 'unit', 'bn' => 'একক', 'en' => 'Unit', 'type' => 'text'],
            ['key' => 'unit_cost', 'bn' => 'ইউনিট খরচ', 'en' => 'Unit cost', 'type' => 'money', 'sort' => 'ingredient_wastes.unit_cost', 'hidden' => true],
            ['key' => 'loss', 'bn' => 'ক্ষতি', 'en' => 'Loss', 'type' => 'money', 'sort' => 'ingredient_wastes.loss'],
            ['key' => 'note', 'bn' => 'নোট', 'en' => 'Note', 'type' => 'text'],
            ['key' => 'user', 'bn' => 'কে লিখেছে', 'en' => 'Entered by', 'type' => 'text', 'hidden' => true],
            ['key' => 'branch', 'bn' => 'শাখা', 'en' => 'Branch', 'type' => 'text', 'hidden' => true],
        ];
    }

    public function query(array $shopIds, Request $request): Builder
    {
        return IngredientWaste::withoutGlobalScopes()->whereIn('ingredient_wastes.shop_id', $shopIds)
            ->leftJoin('users', 'users.id', '=', 'ingredient_wastes.user_id')
            ->leftJoin('shops', 'shops.id', '=', 'ingredient_wastes.shop_id')
            ->select('ingredient_wastes.*', 'users.name as user_name', 'shops.name as branch_name');
    }

    public function searchable(): array
    {
        return ['ingredient_wastes.ingredient_name', 'ingredient_wastes.note'];
    }

    public function dateColumn(): ?string
    {
        return 'ingredient_wastes.date';
    }

    public function defaultDays(): ?int
    {
        return 30;
    }

    public function filters(array $shopIds): array
    {
        return [['key' => 'reason', 'bn' => 'কারণ', 'en' => 'Reason', 'options' => collect(IngredientWaste::REASONS)->map(fn ($r) => ['value' => $r, 'bn' => IngredientWaste::reasonLabel($r), 'en' => ucfirst($r)])->all()]];
    }

    public function applyFilter(Builder $q, string $key, string $value, Request $request): void
    {
        if ($key === 'reason') {
            $q->where('ingredient_wastes.reason', $value);
        }
    }

    public function rows(Collection $records, array $shopIds): array
    {
        $badge = ['spoiled' => 'red', 'expired' => 'amber', 'spilled' => 'blue', 'other' => 'gray'];

        return $records->map(fn ($w) => [
            '_id' => $w->id, 'date' => substr((string) $w->date, 0, 10), 'ref' => 'WS-'.$w->id, 'ingredient' => $w->ingredient_name,
            'reason' => ['v' => IngredientWaste::reasonLabel($w->reason), 'badge' => $badge[$w->reason] ?? 'gray'],
            'qty' => (float) $w->qty, 'unit' => $w->unit ?: '—', 'unit_cost' => (float) $w->unit_cost, 'loss' => (float) $w->loss,
            'note' => $w->note ?: '—', 'user' => $w->user_name, 'branch' => $w->branch_name,
        ])->all();
    }

    public function summary(Builder $filtered): array
    {
        $t = $this->aggregate($filtered, ['count(*) as n', 'coalesce(sum(ingredient_wastes.loss), 0) as loss']);

        return ['date' => (int) $t->n.' টি', 'loss' => round((float) $t->loss, 2)];
    }
}
