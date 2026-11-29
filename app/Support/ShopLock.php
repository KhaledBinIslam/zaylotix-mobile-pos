<?php

namespace App\Support;

use App\Models\Shop;

/**
 * The one lock-order rule for every request that locks product rows or moves the shop's cash_balance / bank_balance
 * (QA Phase 3 D10, widened 2026-11-29 after parallel scenarios S18/S19):
 *
 *     shop row  ->  customer / supplier row  ->  product  ->  size (variant)  ->  supplier lot
 *
 * PosController, ReturnController, SalesController (void), loans, salary, partners and rentals already take the shop row
 * first. Screens that did NOT (expenses, purchases, customer collections, stock-in, damage, stock count, transfers)
 * locked a product or inserted their own row first — MariaDB takes a SHARED lock on the parent `shops` row for the
 * foreign key of every row with a shop_id (the activity log included) — and only later needed the shop row exclusively
 * (`UPDATE shops SET cash_balance`), or were waiting for a checkout that already held the shop row and wanted the same
 * product. Two such requests each hold what the other wants: a deadlock, one request dies with "server temporary problem".
 * First found for money screens (D10); the 2026-11-29 scenarios proved the same for a damage entry and for a stock-in
 * with no payment racing a checkout of the same size, so the rule now applies to every stock-moving screen, paid or not.
 *
 * Call acquire() as the FIRST statement inside the DB::transaction() of any request that will lock products or move
 * cash or bank money, before it locks a customer, supplier or product. The lock lasts until the transaction ends and
 * costs milliseconds (it only makes such screens queue behind a checkout that is in flight, never the other way round
 * for longer than that checkout takes).
 */
final class ShopLock
{
    public static function acquire(): ?Shop
    {
        return Shop::whereKey(Tenancy::id())->lockForUpdate()->first();
    }
}
