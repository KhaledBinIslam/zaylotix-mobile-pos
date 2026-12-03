<?php

namespace App\Support\Ledger;

use App\Models\Scopes\BusinessScope;
use App\Models\Customer;
use App\Support\StockValuation;
use Illuminate\Support\Facades\DB;

/**
 * Where the books stand TODAY, taken straight from the figures the app already keeps and the other screens already show — the cash and
 * bank balances, what customers owe, what suppliers are owed, the stock on the shelves at cost, loans and advances outstanding, the
 * capital. Each is a balance in its account's own side (a positive number is a normal balance).
 *
 * The books are derived, not posted, so these are the ONLY starting points they have: the balance of an account on any other day is
 * today's balance with the movements since taken back out (Books::balanceAt). Nothing here is invented — each line reads the same
 * records as the Accounts page, so the two can never disagree.
 */
final class Anchors
{
    /**
     * @param  array<int>  $shopIds
     * @return array<string,float> account code => balance today (its own side)
     */
    public static function today(array $shopIds): array
    {
        $sum = fn ($q, $col) => (float) $q->sum($col);

        $stock = 0.0;
        $ingredients = 0.0;
        foreach ($shopIds as $id) {
            $stock += StockValuation::total((int) $id);
            $ingredients += StockValuation::ingredients((int) $id);
        }

        return [
            Chart::CASH => $sum(DB::table('shops')->whereIn('id', $shopIds), 'cash_balance'),
            Chart::BANK => $sum(DB::table('shops')->whereIn('id', $shopIds), 'bank_balance'),
            // customers belong to the whole business; the ones created at the chosen branches are what is counted here
            Chart::AR => $sum(Customer::withoutGlobalScope(BusinessScope::class)->whereIn('shop_id', $shopIds), 'due'),
            Chart::COD => $sum(DB::table('online_orders')->whereIn('shop_id', $shopIds)->where('status', 'delivered')->whereNull('cod_settled_at'), 'cod_amount'),
            Chart::INV_GOODS => $stock,
            Chart::INV_ING => $ingredients,
            Chart::EMP_ADV => $sum(DB::table('salary_advances')->whereIn('shop_id', $shopIds), 'outstanding'),
            Chart::LOANS_GIVEN => $sum(DB::table('loans')->whereIn('shop_id', $shopIds)->where('type', 'given'), 'outstanding'),
            // the Accounts page's own rule: what suppliers are owed, plus credit purchases that name no supplier (nobody to pay them down)
            Chart::AP => $sum(DB::table('suppliers')->whereIn('shop_id', $shopIds)->whereNull('deleted_at'), 'payable')
                + $sum(DB::table('purchases')->whereIn('shop_id', $shopIds)->whereNull('supplier_id')->where('method', 'credit'), 'amount'),
            Chart::CUST_ADV => $sum(Customer::withoutGlobalScope(BusinessScope::class)->whereIn('shop_id', $shopIds), 'advance_balance'),
            // online orders that are not delivered yet count in the books once delivered; until then the money already received for them is a
            // liability and the goods that already left the shelf are an asset "out for delivery"
            Chart::ONLINE_ADV => (float) DB::table('sale_payments as p')->joinSub(Journal::inFlightOnlineSales($shopIds)->select('s.id'), 'f', 'f.id', '=', 'p.sale_id')
                ->whereNotIn('p.method', ['cod', 'trade_credit'])->sum('p.amount'),
            Chart::IN_TRANSIT => (float) DB::table('sale_items as i')->joinSub(Journal::inFlightOnlineSales($shopIds)->select('s.id'), 'f', 'f.id', '=', 'i.sale_id')
                ->sum(DB::raw('i.qty * coalesce(i.cost, 0)')),
            Chart::LOANS_TAKEN => $sum(DB::table('loans')->whereIn('shop_id', $shopIds)->where('type', 'taken'), 'outstanding'),
            Chart::CAPITAL => $sum(DB::table('shops')->whereIn('id', $shopIds), 'capital'),
        ];
    }
}
