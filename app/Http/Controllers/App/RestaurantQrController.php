<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\RestaurantTable;
use App\Support\Tenancy;
use Illuminate\Support\Str;
use Inertia\Inertia;

/** The owner's printable QR sheet: one QR per table (opens the menu with that table already chosen) plus one shop QR (the customer picks the table). */
class RestaurantQrController extends Controller
{
    public function index()
    {
        $shop = Tenancy::shop();
        if (! $shop->catalog_slug) {
            $slug = null;
            do {
                $slug = Str::slug($shop->name_en ?: 'menu', '-').'-'.Str::lower(Str::random(6));
            } while (\App\Models\Shop::withoutGlobalScopes()->where('catalog_slug', $slug)->exists());
            $shop->update(['catalog_slug' => $slug]);
        }

        $tables = RestaurantTable::orderBy('id')->get();
        foreach ($tables->whereNull('qr_token') as $t) {
            $t->update(['qr_token' => Str::lower(Str::random(12))]);
        }
        $base = route('menu.show', $shop->catalog_slug);

        return Inertia::render('App/Restaurant/Qr', [
            'shopUrl' => $base,
            'tables' => $tables->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'url' => $base.'?t='.$t->qr_token])->values(),
        ]);
    }
}
