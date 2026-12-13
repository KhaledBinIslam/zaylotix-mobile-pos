<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\JewelleryItem;
use App\Models\ProductCategory;
use App\Models\Unit;
use App\Support\GoldWeight;
use App\Support\Jewellery;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * গয়না (feature: jewellery) — the gold/silver stock by weight, the day's rate per vori, and a calculator page
 * (karat converter, price of a piece, value of old gold). The calculator writes nothing to the books.
 */
class JewelleryController extends Controller
{
    public function index(Request $request)
    {
        $metal = $request->query('metal');
        $grade = $request->query('grade');
        $q = trim((string) $request->query('q', ''));

        $items = JewelleryItem::query()
            ->with('product:id,name,price,stock,barcode,emoji,category_id', 'product.category:id,name')
            ->whereHas('product')
            ->when(array_key_exists((string) $metal, GoldWeight::GRADES), fn ($x) => $x->where('metal', $metal))
            ->when($grade, fn ($x) => $x->where('grade', $grade))
            ->when($q !== '', fn ($x) => $x->where(fn ($w) => $w->where('title', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%")))
            ->orderByDesc('id')
            ->paginate(30)->withQueryString()
            ->through(fn (JewelleryItem $i) => [
                'id' => $i->id, 'title' => $i->title, 'code' => $i->code, 'metal' => $i->metal, 'grade' => $i->grade,
                'gradeLabel' => GoldWeight::gradeLabel($i->metal, $i->grade), 'points' => $i->weight_points,
                'weight' => GoldWeight::label($i->weight_points), 'making' => $i->making_charge, 'stone' => $i->stone_charge,
                'price' => (float) $i->product->price, 'stock' => (float) $i->product->stock, 'emoji' => $i->product->emoji,
                'category' => $i->product->category?->name,
            ]);

        // what is in the cabinet now, per metal and grade: pieces, total weight and selling value
        $summary = DB::table('jewellery_items as j')
            ->join('products as p', 'p.id', '=', 'j.product_id')
            ->where('j.shop_id', Tenancy::id())->whereNull('p.deleted_at')->where('p.stock', '>', 0)
            ->groupBy('j.metal', 'j.grade')
            ->selectRaw('j.metal, j.grade, SUM(p.stock) as pieces, SUM(p.stock * j.weight_points) as points, SUM(p.stock * p.price) as value')
            ->get()
            ->map(fn ($r) => [
                'metal' => $r->metal, 'grade' => $r->grade, 'label' => GoldWeight::gradeLabel($r->metal, $r->grade),
                'pieces' => (int) $r->pieces, 'points' => (int) $r->points, 'weight' => GoldWeight::label((int) $r->points), 'value' => (float) $r->value,
            ])->values();

        $rates = Jewellery::rates();

        return Inertia::render('App/Jewellery/Index', [
            'items' => $items,
            'summary' => $summary,
            'rates' => collect(GoldWeight::GRADES)->flatMap(fn ($grades, $m) => collect($grades)->map(fn ($g) => [
                'metal' => $m, 'grade' => $g, 'label' => GoldWeight::gradeLabel($m, $g), 'rate' => $rates[$m.'.'.$g] ?? null,
            ]))->values(),
            'categories' => ProductCategory::orderBy('name')->get(['id', 'name', 'emoji']),
            'filters' => ['metal' => $metal, 'grade' => $grade, 'q' => $q],
            'canManage' => $request->user()->hasPermission('stock'),
        ]);
    }

    public function calculator()
    {
        $rates = Jewellery::rates();

        return Inertia::render('App/Jewellery/Calculator', [
            'rates' => collect(GoldWeight::GRADES)->flatMap(fn ($grades, $m) => collect($grades)->map(fn ($g) => [
                'key' => $m.'.'.$g, 'label' => GoldWeight::gradeLabel($m, $g), 'rate' => $rates[$m.'.'.$g] ?? null,
            ]))->values(),
        ]);
    }

    public function saveRates(Request $request)
    {
        $data = $request->validate([
            'rates' => ['required', 'array', 'max:20'],
            'rates.*.metal' => ['required', Rule::in(array_keys(GoldWeight::GRADES))],
            'rates.*.grade' => ['required', Rule::in(GoldWeight::GRADES['gold'])],
            'rates.*.rate' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);
        $changed = Jewellery::saveRates($data['rates']);

        return back()->with('success', "আজকের দর সেভ হয়েছে — {$changed}টি গয়নার দাম নতুন দরে বসানো হয়েছে।");
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->itemRules() + [
            'metal' => ['required', Rule::in(array_keys(GoldWeight::GRADES))],
            'grade' => ['required', Rule::in(GoldWeight::GRADES['gold'])],
            'category_id' => ['nullable', Rule::exists('product_categories', 'id')->where('shop_id', Tenancy::id())],
            'qty' => ['required', 'integer', 'min:0', 'max:100000'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        ]);
        $unitId = Unit::where('name', 'like', '%পিস%')->value('id');
        $item = Jewellery::add($data + ['unit_id' => $unitId, 'weight_points' => $this->points($request)]);

        return back()->with('success', "{$item->title} ({$item->code}) স্টকে যোগ হয়েছে।");
    }

    public function update(Request $request, JewelleryItem $item)
    {
        $data = $request->validate($this->itemRules());
        Jewellery::edit($item, $data + ['weight_points' => $this->points($request)]);

        return back()->with('success', 'গয়নার ওজন / মজুরি ঠিক করা হয়েছে, দামও বদলেছে।');
    }

    private function itemRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:120'],
            'vori' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'anna' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'rati' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'point' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'making_charge' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'stone_charge' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ];
    }

    private function points(Request $request): int
    {
        $points = GoldWeight::toPoints((float) $request->input('vori'), (float) $request->input('anna'), (float) $request->input('rati'), (float) $request->input('point'));
        if ($points <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages(['vori' => 'গয়নার ওজন লিখুন (ভরি / আনা / রতি / পয়েন্ট)।']);
        }

        return $points;
    }
}
