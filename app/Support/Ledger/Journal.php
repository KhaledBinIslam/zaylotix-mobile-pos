<?php

namespace App\Support\Ledger;

use Illuminate\Support\Facades\DB;

/**
 * The derived journal: the shop's own records (bills, payments, purchases, expenses …) read as double-entry vouchers, the way an
 * accounting system that posts at the moment of a transaction would have booked them. NOTHING is stored and nothing the shop does
 * is changed — it is a read-only view, rebuilt on every request, so it can never drift from the records it is made of.
 *
 * A voucher: ['date','type','ref','memo','lines' => [['a' => account code, 'dr' => 0.0, 'cr' => 0.0, 'party' => null|['t'=>'c'|'s','id'=>int,'name'=>string]]]].
 * Every voucher balances to the paisa (a test builds them from real flows and checks every one); an amount that does not tie out
 * (an overpaid bill, a total that disagrees with its parts) lands in the revenue line, where an accountant would look for it.
 *
 * What it covers: counter and online bills (payments by method, credit, discount, VAT, service charge, cost of goods), refunds,
 * customer collections, purchases, supplier payments and returns, expenses, salaries and advances, the cash ledger, owner capital
 * and drawings, loans, courier COD settlements, damage and ingredient wastage. What it leaves out is listed in Books::notCovered().
 *
 * Voided bills (and the returns of a voided bill) are left out, exactly as the Reports leave them out — they net to nothing.
 */
final class Journal
{
    /**
     * @param  array<int>  $shopIds
     * @return array{vouchers: array<int,array<string,mixed>>, accounts: array<string,array<string,mixed>>}
     */
    public static function build(array $shopIds, string $from, string $to): array
    {
        $accounts = Chart::fixed();
        $v = array_merge(
            self::sales($shopIds, $from, $to),
            self::onlineInFlight($shopIds, $from, $to),
            self::returns($shopIds, $from, $to),
            self::exchangeChange($shopIds, $from, $to),
            self::voidCredits($shopIds, $from, $to),
            self::collections($shopIds, $from, $to),
            self::purchases($shopIds, $from, $to),
            self::stockIns($shopIds, $from, $to),
            self::supplierPayments($shopIds, $from, $to),
            self::supplierReturns($shopIds, $from, $to),
            self::expenses($shopIds, $from, $to, $accounts),
            self::salaries($shopIds, $from, $to),
            self::cashEntries($shopIds, $from, $to),
            self::partners($shopIds, $from, $to),
            self::loans($shopIds, $from, $to),
            self::couriers($shopIds, $from, $to),
            self::damages($shopIds, $from, $to),
            self::ingredientWaste($shopIds, $from, $to),
        );

        $order = ['sales' => 1, 'credit-sale' => 2, 'online-pending' => 2, 'return' => 3, 'exchange-change' => 3, 'void-credit' => 3, 'collection' => 4, 'courier-settlement' => 5, 'purchase' => 6, 'stock-in' => 6, 'supplier-payment' => 7, 'supplier-return' => 8, 'expense' => 9, 'salary' => 10, 'cash-entry' => 11, 'partner' => 12, 'loan' => 13, 'damage' => 14, 'wastage' => 15];
        usort($v, fn ($a, $b) => [$a['date'], $order[$a['type']] ?? 99, $a['ref']] <=> [$b['date'], $order[$b['type']] ?? 99, $b['ref']]);

        return ['vouchers' => $v, 'accounts' => $accounts];
    }

    // ---------------------------------------------------------------- helpers

    private static function line(string $account, float $dr, float $cr, ?array $party = null): array
    {
        // one signed amount per line: a negative debit is a credit and the other way round
        $net = round($dr - $cr, 2);

        return ['a' => $account, 'dr' => $net > 0 ? $net : 0.0, 'cr' => $net < 0 ? -$net : 0.0, 'party' => $party];
    }

    /** @param  array<int,array<string,mixed>>  $lines */
    private static function voucher(string $date, string $type, string $ref, string|array $memo, array $lines): ?array
    {
        $lines = array_values(array_filter($lines, fn ($l) => $l['dr'] != 0.0 || $l['cr'] != 0.0));
        [$en, $bn] = is_array($memo) ? [(string) $memo['en'], (string) ($memo['bn'] ?? $memo['en'])] : [$memo, $memo];

        // 'memo' (English) is what the books' own logic reads; 'memo_bn' is what a Bengali screen shows
        return $lines ? ['date' => substr($date, 0, 10), 'type' => $type, 'ref' => $ref, 'memo' => $en, 'memo_bn' => $bn, 'lines' => $lines] : null;
    }

    private static function party(string $type, $id, ?string $name): ?array
    {
        return $id ? ['t' => $type, 'id' => (int) $id, 'name' => $name ?: ($type === 'c' ? 'Customer #'.$id : 'Supplier #'.$id)] : null;
    }

    private static function between($q, string $col, string $from, string $to)
    {
        return $q->where($col, '>=', $from)->where($col, '<=', $to);
    }

    /** [customers, suppliers] names by id for the ids a query returned */
    private static function names(string $table, iterable $ids): array
    {
        $ids = collect($ids)->filter()->unique()->values();

        return $ids->isEmpty() ? [] : DB::table($table)->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    // ---------------------------------------------------------------- the sources

    /** counter and online bills: one summary voucher per day, plus one voucher of its own for every bill left (part) on credit */
    private static function sales(array $shopIds, string $from, string $to): array
    {
        $rows = self::between(
            DB::table('sales as s')->whereIn('s.shop_id', $shopIds)->whereNull('s.voided_at')->where('s.counted_in_reports', 1),
            's.date', $from, $to
        )->selectRaw("s.id, s.date, s.invoice_no, s.sale_type, s.customer_id, s.discount, s.service_charge, s.vat, s.total, s.payment_mode,
            (select coalesce(sum(p.amount), 0) from sale_payments p where p.sale_id = s.id) as paid,
            (select coalesce(sum(p.amount), 0) from sale_payments p where p.sale_id = s.id and p.method = 'cash') as p_cash,
            (select coalesce(sum(p.amount), 0) from sale_payments p where p.sale_id = s.id and p.method = 'cod') as p_cod,
            (select coalesce(sum(p.amount), 0) from sale_payments p where p.sale_id = s.id and p.method = 'trade_credit') as p_tc,
            (select count(*) from sale_payments p where p.sale_id = s.id) as n_pay,
            (select coalesce(sum(i.qty * coalesce(i.cost, 0)), 0) from sale_items i where i.sale_id = s.id) as cost_all,
            (select coalesce(sum(i.qty * coalesce(i.cost, 0)), 0) from sale_items i where i.sale_id = s.id and exists (select 1 from product_recipes r where r.product_id = i.product_id)) as cost_ing")
            ->orderBy('s.date')->orderBy('s.id')->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $customers = self::names('customers', $rows->pluck('customer_id'));

        $daily = [];
        $dailyCount = [];
        $out = [];
        foreach ($rows as $r) {
            $total = round((float) $r->total, 2);
            $paid = round((float) $r->paid, 2);
            if ((int) $r->n_pay === 0) { // an older bill: one payment mode for the whole of it
                $mode = (string) $r->payment_mode;
                $cash = $mode === 'cash' ? $total : 0.0;
                $bank = in_array($mode, ['bkash', 'nagad', 'gateway', 'bank', 'card'], true) ? $total : 0.0;
                $ar = $mode === 'credit' ? $total : 0.0;
                $cod = $tc = 0.0;
                if ($cash + $bank + $ar == 0.0) {
                    $cash = $total;
                }
            } else {
                $cash = round((float) $r->p_cash, 2);
                $cod = round((float) $r->p_cod, 2);
                $tc = round((float) $r->p_tc, 2);
                $bank = round($paid - $cash - $cod - $tc, 2);
                $ar = max(0.0, round($total - $paid, 2));
            }
            $discount = round((float) $r->discount, 2);
            $vat = round((float) $r->vat, 2);
            $service = round((float) $r->service_charge, 2);
            // the revenue line is the balancing one: whatever the payments, the credit and the discount add up to, less VAT and the service charge
            $revenue = round($cash + $bank + $cod + $tc + $ar + $discount - $vat - $service, 2);
            $costAll = round((float) $r->cost_all, 2);
            $costIng = min($costAll, round((float) $r->cost_ing, 2));
            $party = $ar > 0.004 ? self::party('c', $r->customer_id, $customers[$r->customer_id] ?? null) : null;
            $lines = [
                self::line(Chart::CASH, $cash, 0), self::line(Chart::BANK, $bank, 0), self::line(Chart::COD, $cod, 0), self::line(Chart::CUST_ADV, $tc, 0),
                self::line(Chart::AR, $ar, 0, $party), self::line(Chart::DISCOUNTS, $discount, 0),
                self::line($r->sale_type === 'online' ? Chart::SALES_ONLINE : Chart::SALES_COUNTER, 0, $revenue),
                self::line(Chart::VAT, 0, $vat), self::line(Chart::SERVICE, 0, $service),
                self::line(Chart::COGS, $costAll, 0), self::line(Chart::INV_ING, 0, $costIng), self::line(Chart::INV_GOODS, 0, round($costAll - $costIng, 2)),
            ];

            if ($ar > 0.004) { // a bill left on credit has a customer: its own voucher, so the customer's ledger can show it
                $out[] = self::voucher($r->date, 'credit-sale', (string) $r->invoice_no, ['en' => 'Credit sale — '.($party['name'] ?? '—'), 'bn' => 'বাকিতে বিক্রি — '.($party['name'] ?? '—')], $lines);

                continue;
            }
            $d = substr((string) $r->date, 0, 10);
            foreach ($lines as $l) {
                $daily[$d][$l['a']] = ($daily[$d][$l['a']] ?? 0.0) + round($l['dr'] - $l['cr'], 2);
            }
            $dailyCount[$d] = ($dailyCount[$d] ?? 0) + 1;
        }
        foreach ($daily as $d => $byAccount) {
            $lines = [];
            foreach ($byAccount as $code => $net) {
                $lines[] = self::line($code, $net, 0);
            }
            $out[] = self::voucher($d, 'sales', 'SALES-'.$d, ['en' => 'Sales of the day — '.$dailyCount[$d].' bill(s)', 'bn' => 'দিনের বিক্রি — '.$dailyCount[$d].' টি বিল'], $lines);
        }

        return array_values(array_filter($out));
    }

    /** the online bills that are not a sale yet: not delivered, not voided, not sent back — their money and goods are "in flight" */
    public static function inFlightOnlineSales(array $shopIds)
    {
        return DB::table('sales as s')->whereIn('s.shop_id', $shopIds)->where('s.sale_type', 'online')->whereNull('s.voided_at')->where('s.counted_in_reports', 0)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('online_orders as o')->whereColumn('o.sale_id', 's.id')->whereIn('o.status', ['cancelled', 'returned']));
    }

    /**
     * An online order is not a sale until it is delivered (the Reports do the same). But the app has already taken the goods off the shelf
     * and the customer's prepayment into the cash or bank balance, so — until the order is delivered and its bill takes over — one voucher
     * per day holds the prepayment as a liability and the goods as stock "out for delivery".
     */
    private static function onlineInFlight(array $shopIds, string $from, string $to): array
    {
        $rows = self::between(self::inFlightOnlineSales($shopIds), 's.date', $from, $to)->selectRaw("s.date,
            (select coalesce(sum(p.amount), 0) from sale_payments p where p.sale_id = s.id and p.method = 'cash') as p_cash,
            (select coalesce(sum(p.amount), 0) from sale_payments p where p.sale_id = s.id and p.method not in ('cash', 'cod', 'trade_credit')) as p_bank,
            (select coalesce(sum(i.qty * coalesce(i.cost, 0)), 0) from sale_items i where i.sale_id = s.id) as cost_all,
            (select coalesce(sum(i.qty * coalesce(i.cost, 0)), 0) from sale_items i where i.sale_id = s.id and exists (select 1 from product_recipes r where r.product_id = i.product_id)) as cost_ing")->get();

        $daily = [];
        foreach ($rows as $r) {
            $d = substr((string) $r->date, 0, 10);
            $daily[$d] ??= ['cash' => 0.0, 'bank' => 0.0, 'cost' => 0.0, 'ing' => 0.0, 'n' => 0];
            $daily[$d]['cash'] += (float) $r->p_cash;
            $daily[$d]['bank'] += (float) $r->p_bank;
            $daily[$d]['cost'] += (float) $r->cost_all;
            $daily[$d]['ing'] += min((float) $r->cost_all, (float) $r->cost_ing);
            $daily[$d]['n']++;
        }
        $out = [];
        foreach ($daily as $d => $x) {
            $cash = round($x['cash'], 2);
            $bank = round($x['bank'], 2);
            $cost = round($x['cost'], 2);
            $ing = round($x['ing'], 2);
            $out[] = self::voucher((string) $d, 'online-pending', 'ONL-'.$d, ['en' => 'Online orders not delivered yet — '.$x['n'].' order(s)', 'bn' => 'ডেলিভারির আগের অনলাইন অর্ডার — '.$x['n'].' টি'], [
                self::line(Chart::CASH, $cash, 0), self::line(Chart::BANK, $bank, 0), self::line(Chart::ONLINE_ADV, 0, round($cash + $bank, 2)),
                self::line(Chart::IN_TRANSIT, $cost, 0), self::line(Chart::INV_ING, 0, $ing), self::line(Chart::INV_GOODS, 0, round($cost - $ing, 2)),
            ]);
        }

        return array_values(array_filter($out));
    }

    /** refunds: the sale taken back, the money (or credit) given, and the cost of the goods that came back */
    private static function returns(array $shopIds, string $from, string $to): array
    {
        $rows = self::between(
            DB::table('returns as r')->leftJoin('sales as s', 's.id', '=', 'r.sale_id')->whereIn('r.shop_id', $shopIds)
                ->where(fn ($w) => $w->whereNull('r.sale_id')->orWhereNull('s.voided_at')), // returns of a live bill only
            'r.date', $from, $to
        )->selectRaw('r.id, r.date, r.refund, r.cost, r.applied_to_due, r.refund_cash, r.refund_bank, r.refund_due, r.exchange_sale_id, r.customer_id as r_customer, s.customer_id as s_customer, s.invoice_no,
            exists (select 1 from product_recipes pr where pr.product_id = r.product_id) as is_ing')->orderBy('r.id')->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $names = self::names('customers', $rows->flatMap(fn ($r) => [$r->r_customer, $r->s_customer]));

        $out = [];
        foreach ($rows as $r) {
            $refund = round((float) $r->refund, 2);
            $legs = $r->refund_cash !== null || $r->refund_bank !== null || $r->refund_due !== null;
            $exchange = $r->exchange_sale_id !== null; // an exchange gives the customer a credit note for the goods, which the replacement bill then spends
            $cash = $exchange ? 0.0 : ($legs ? round((float) $r->refund_cash, 2) : ((int) $r->applied_to_due ? 0.0 : $refund)); // an older refund: from the drawer unless it was set against the due
            $bank = $exchange ? 0.0 : ($legs ? round((float) $r->refund_bank, 2) : 0.0);
            $due = $exchange ? 0.0 : ($legs ? round((float) $r->refund_due, 2) : ((int) $r->applied_to_due ? $refund : 0.0));
            $credit = round($refund - $cash - $bank - $due, 2); // what was given as store / exchange credit instead of money
            $cid = $r->r_customer ?: $r->s_customer;
            $cost = round((float) $r->cost, 2);
            $out[] = self::voucher($r->date, 'return', 'RET-'.$r->id, ['en' => 'Return'.($r->invoice_no ? ' of '.$r->invoice_no : ''), 'bn' => 'ফেরত'.($r->invoice_no ? ' — '.$r->invoice_no : '')], [
                self::line(Chart::RETURNS, $refund, 0),
                self::line(Chart::CASH, 0, $cash), self::line(Chart::BANK, 0, $bank), self::line(Chart::AR, 0, $due, $due > 0 ? self::party('c', $cid, $names[$cid] ?? null) : null),
                self::line(Chart::CUST_ADV, 0, $credit),
                self::line((int) $r->is_ing ? Chart::INV_ING : Chart::INV_GOODS, $cost, 0), self::line(Chart::COGS, 0, $cost),
            ]);
        }

        return array_values(array_filter($out));
    }

    /**
     * An exchange for something cheaper: the goods taken back are worth more than the replacement, so the shop pays the difference back
     * the way the original bill was paid (cash, bank — see ReturnController::refundLegs). The replacement bill spent only its own price of
     * the credit note; this voucher pays out the rest. (When the customer owed money the difference may instead have reduced his due —
     * the app does not record which, so that case shows up in the opening balances.)
     */
    private static function exchangeChange(array $shopIds, string $from, string $to): array
    {
        $rows = self::between(
            DB::table('sales as e')->join('returns as r', 'r.exchange_sale_id', '=', 'e.id')->whereIn('e.shop_id', $shopIds)->where('e.sale_type', 'exchange')->whereNull('e.voided_at'),
            'e.date', $from, $to
        )->groupBy('e.id', 'e.date', 'e.total', 'e.invoice_no')->selectRaw('e.id, e.date, e.total, e.invoice_no, sum(r.refund) as credit, min(r.sale_id) as original')->orderBy('e.id')->get();
        $rows = $rows->filter(fn ($x) => round((float) $x->credit - (float) $x->total, 2) > 0.004)->values();
        if ($rows->isEmpty()) {
            return [];
        }
        $paid = DB::table('sale_payments')->whereIn('sale_id', $rows->pluck('original'))->selectRaw('sale_id, method, sum(amount) as a')->groupBy('sale_id', 'method')->get()->groupBy('sale_id');
        $mode = DB::table('sales')->whereIn('id', $rows->pluck('original'))->pluck('payment_mode', 'id');

        return $rows->map(function ($x) use ($paid, $mode) {
            $owed = round((float) $x->credit - (float) $x->total, 2);
            $tenders = $paid->get($x->original, collect());
            $tendered = (float) $tenders->sum('a');
            if ($tenders->isEmpty()) {
                $bank = in_array($mode[$x->original] ?? '', ['bkash', 'nagad', 'bank', 'card'], true) ? $owed : 0.0;
            } else {
                $bank = $tendered > 0 ? round($owed * (float) $tenders->whereIn('method', ['bkash', 'nagad', 'gateway', 'bank', 'card'])->sum('a') / $tendered, 2) : 0.0;
            }

            return self::voucher($x->date, 'exchange-change', 'EXC-'.$x->invoice_no, ['en' => 'Change paid back on exchange '.$x->invoice_no, 'bn' => 'এক্সচেঞ্জে ফেরত দেওয়া টাকা — '.$x->invoice_no], [
                self::line(Chart::CUST_ADV, $owed, 0), self::line(Chart::CASH, 0, round($owed - $bank, 2)), self::line(Chart::BANK, 0, $bank),
            ]);
        })->filter()->values()->all();
    }

    /**
     * A bill that was voided after the customer had paid part of it: the money he paid against THAT bill is kept as his store credit
     * (SaleReversal::releaseDue) — the collection stays, the bill goes, and the credit takes the bill's place. (A payment taken at the due
     * screen without choosing a bill is not tied to one; if voiding pushes the due below zero that part also becomes credit, but the app does
     * not record how much, so it shows up in the opening balances.)
     */
    private static function voidCredits(array $shopIds, string $from, string $to): array
    {
        $rows = DB::table('sales as s')->whereIn('s.shop_id', $shopIds)->whereNotNull('s.voided_at')->whereNotNull('s.customer_id')
            ->whereDate('s.voided_at', '>=', $from)->whereDate('s.voided_at', '<=', $to)->selectRaw("s.id, s.invoice_no, s.customer_id, date(s.voided_at) as vd, s.total, s.payment_mode,
            (select count(*) from sale_payments p where p.sale_id = s.id) as n_pay,
            (select coalesce(sum(p.amount), 0) from sale_payments p where p.sale_id = s.id) as tendered,
            (select coalesce(sum(coalesce(r.refund_due, case when r.applied_to_due then r.refund else 0 end)), 0) from returns r where r.sale_id = s.id) as refund_due,
            (select coalesce(sum(x.amount), 0) from payments x where x.sale_id = s.id) as linked")->orderBy('s.id')->get();
        $rows = $rows->filter(fn ($s) => (float) $s->linked > 0.004)->values();
        if ($rows->isEmpty()) {
            return [];
        }
        $names = self::names('customers', $rows->pluck('customer_id'));

        return $rows->map(function ($s) use ($names) {
            $tendered = (int) $s->n_pay > 0 ? (float) $s->tendered : ($s->payment_mode === 'credit' ? 0.0 : (float) $s->total);
            $outstanding = max(0.0, round((float) $s->total - $tendered - (float) $s->refund_due, 2));
            $credit = round(min((float) $s->linked, $outstanding), 2);
            $party = self::party('c', $s->customer_id, $names[$s->customer_id] ?? null);

            return self::voucher((string) $s->vd, 'void-credit', 'VC-'.$s->invoice_no, ['en' => 'Store credit from voided bill '.$s->invoice_no, 'bn' => 'বাতিল বিলের স্টোর ক্রেডিট — '.$s->invoice_no], [self::line(Chart::AR, $credit, 0, $party), self::line(Chart::CUST_ADV, 0, $credit)]);
        })->filter()->values()->all();
    }

    /** money collected from customers against their due (a voided collection and its reversing row cancel and are left out) */
    private static function collections(array $shopIds, string $from, string $to): array
    {
        $rows = self::between(
            DB::table('payments as p')->whereIn('p.shop_id', $shopIds)->where('p.amount', '>', 0)->whereNull('p.voided_at')->whereNull('p.void_of_payment_id'),
            'p.date', $from, $to
        )->select('p.id', 'p.date', 'p.amount', 'p.method', 'p.customer_id')->orderBy('p.id')->get();
        $names = self::names('customers', $rows->pluck('customer_id'));

        return $rows->map(function ($p) use ($names) {
            $amount = round((float) $p->amount, 2);
            $debit = $p->method === 'cash' ? Chart::CASH : ($p->method === 'advance' ? Chart::CUST_ADV : Chart::BANK);
            $party = self::party('c', $p->customer_id, $names[$p->customer_id] ?? null);

            return self::voucher($p->date, 'collection', 'PAY-'.$p->id, ['en' => 'Collection — '.($party['name'] ?? '—'), 'bn' => 'বাকি আদায় — '.($party['name'] ?? '—')], [self::line($debit, $amount, 0), self::line(Chart::AR, 0, $amount, $party)]);
        })->filter()->values()->all();
    }

    /** goods received: into ingredient stock, into dish / goods stock, or — when no stock was added — straight to cost */
    private static function purchases(array $shopIds, string $from, string $to): array
    {
        $rows = self::between(DB::table('purchases as p')->whereIn('p.shop_id', $shopIds)->where('p.status', 'received'), 'p.date', $from, $to)
            ->select('p.id', 'p.date', 'p.amount', 'p.method', 'p.supplier_id', 'p.supplier', 'p.memo', 'p.ingredient_id', 'p.product_id')->orderBy('p.id')->get();
        $names = self::names('suppliers', $rows->pluck('supplier_id'));

        return $rows->map(function ($p) use ($names) {
            $amount = round((float) $p->amount, 2);
            $party = self::party('s', $p->supplier_id, $names[$p->supplier_id] ?? $p->supplier);
            $debit = $p->ingredient_id ? Chart::INV_ING : ($p->product_id ? Chart::INV_GOODS : Chart::UNSTOCKED);
            $credit = $p->method === 'cash' ? Chart::CASH : ($p->method === 'credit' ? Chart::AP : Chart::BANK);
            $who = $names[$p->supplier_id] ?? $p->supplier ?? '—';

            return self::voucher($p->date, 'purchase', 'PUR-'.$p->id, ['en' => 'Purchase — '.$who.($p->memo ? ' ('.$p->memo.')' : ''), 'bn' => 'ক্রয় — '.$who.($p->memo ? ' ('.$p->memo.')' : '')], [
                self::line($debit, $amount, 0), self::line($credit, 0, $amount, $credit === Chart::AP ? $party : null),
            ]);
        })->filter()->values()->all();
    }

    /**
     * Goods taken in on a stock-in screen (the stock-in sheet, the opening-stock grid, the supplier-lot sheet) and paid for there: into the
     * goods stock, out of the drawer or the bank — or onto the supplier's account when it was bought on credit. The payment event is saved
     * by SupplierPayable::apply, the one place that money moves. (Stock taken in with no supplier or no payment method moves no money and
     * has no record; it shows in the stock's opening balance.)
     */
    private static function stockIns(array $shopIds, string $from, string $to): array
    {
        $rows = self::between(DB::table('stock_in_payments as p')->whereIn('p.shop_id', $shopIds), 'p.date', $from, $to)
            ->select('p.id', 'p.date', 'p.amount', 'p.method', 'p.supplier_id')->orderBy('p.id')->get();
        $names = self::names('suppliers', $rows->pluck('supplier_id'));

        return $rows->map(function ($p) use ($names) {
            $amount = round((float) $p->amount, 2);
            $party = self::party('s', $p->supplier_id, $names[$p->supplier_id] ?? null);
            $credit = $p->method === 'credit' ? Chart::AP : ($p->method === 'bank' ? Chart::BANK : Chart::CASH);
            $who = $party['name'] ?? 'supplier';

            return self::voucher($p->date, 'stock-in', 'SI-'.$p->id, ['en' => 'Stock received from '.$who, 'bn' => 'স্টক-ইন — '.($party['name'] ?? '')], [
                self::line(Chart::INV_GOODS, $amount, 0), self::line($credit, 0, $amount, $credit === Chart::AP ? $party : null),
            ]);
        })->filter()->values()->all();
    }

    private static function supplierPayments(array $shopIds, string $from, string $to): array
    {
        $rows = self::between(DB::table('supplier_payments as p')->whereIn('p.shop_id', $shopIds), 'p.date', $from, $to)->select('p.id', 'p.date', 'p.amount', 'p.method', 'p.supplier_id')->orderBy('p.id')->get();
        $names = self::names('suppliers', $rows->pluck('supplier_id'));

        return $rows->map(function ($p) use ($names) {
            $amount = round((float) $p->amount, 2);
            $party = self::party('s', $p->supplier_id, $names[$p->supplier_id] ?? null);

            return self::voucher($p->date, 'supplier-payment', 'SP-'.$p->id, ['en' => 'Paid to '.($party['name'] ?? 'supplier'), 'bn' => 'সাপ্লায়ারকে পরিশোধ — '.($party['name'] ?? '')], [
                self::line(Chart::AP, $amount, 0, $party), self::line($p->method === 'cash' ? Chart::CASH : Chart::BANK, 0, $amount),
            ]);
        })->filter()->values()->all();
    }

    private static function supplierReturns(array $shopIds, string $from, string $to): array
    {
        $rows = self::between(DB::table('supplier_returns as r')->whereIn('r.shop_id', $shopIds), 'r.date', $from, $to)->select('r.id', 'r.date', 'r.amount', 'r.settlement_method', 'r.supplier_id', 'r.supplier')->orderBy('r.id')->get();
        $names = self::names('suppliers', $rows->pluck('supplier_id'));

        return $rows->map(function ($r) use ($names) {
            $amount = round((float) $r->amount, 2);
            $party = self::party('s', $r->supplier_id, $names[$r->supplier_id] ?? $r->supplier);
            $debit = $r->settlement_method === 'cash' ? Chart::CASH : ($r->settlement_method === 'bank' ? Chart::BANK : Chart::AP);

            return self::voucher($r->date, 'supplier-return', 'SR-'.$r->id, ['en' => 'Returned to '.($party['name'] ?? 'supplier'), 'bn' => 'সাপ্লায়ারকে ফেরত — '.($party['name'] ?? '')], [
                self::line($debit, $amount, 0, $debit === Chart::AP ? $party : null), self::line(Chart::INV_GOODS, 0, $amount),
            ]);
        })->filter()->values()->all();
    }

    /** expenses, one account per category name (an expense account is created here, by name, the first time its category appears) */
    private static function expenses(array $shopIds, string $from, string $to, array &$accounts): array
    {
        $rows = self::between(
            DB::table('expenses as e')->leftJoin('expense_categories as c', 'c.id', '=', 'e.expense_category_id')->whereIn('e.shop_id', $shopIds),
            'e.date', $from, $to
        )->select('e.id', 'e.date', 'e.amount', 'e.method', 'e.memo', 'c.name as cat', 'c.name_en as cat_en')->orderBy('e.id')->get();

        return $rows->map(function ($e) use (&$accounts) {
            $key = Chart::expenseKey($e->cat);
            if (! isset($accounts[$key])) {
                $accounts[$key] = ['bn' => $e->cat, 'en' => $e->cat_en ?: $e->cat, 'type' => 'expense'];
            }
            $amount = round((float) $e->amount, 2);

            return self::voucher($e->date, 'expense', 'EXP-'.$e->id, ['en' => ($e->cat_en ?: $e->cat ?: 'Expense').($e->memo ? ' — '.$e->memo : ''), 'bn' => ($e->cat ?: 'খরচ').($e->memo ? ' — '.$e->memo : '')], [
                self::line($key, $amount, 0), self::line($e->method === 'bank' ? Chart::BANK : Chart::CASH, 0, $amount),
            ]);
        })->filter()->values()->all();
    }

    /** payroll paid through the HR screen: the salary (what was paid plus what was taken back from an advance) and the advances themselves */
    private static function salaries(array $shopIds, string $from, string $to): array
    {
        $pay = self::between(DB::table('salary_payments as p')->join('employees as e', 'e.id', '=', 'p.employee_id')->whereIn('p.shop_id', $shopIds), 'p.paid_date', $from, $to)
            ->select('p.id', 'p.paid_date', 'p.net_paid', 'p.advance_deduction', 'p.method', 'p.month', 'e.name')->orderBy('p.id')->get();
        $adv = self::between(DB::table('salary_advances as a')->join('employees as e', 'e.id', '=', 'a.employee_id')->whereIn('a.shop_id', $shopIds), 'a.date', $from, $to)
            ->select('a.id', 'a.date', 'a.amount', 'a.method', 'e.name')->orderBy('a.id')->get();

        $out = [];
        foreach ($pay as $p) {
            $net = round((float) $p->net_paid, 2);
            $ded = round((float) $p->advance_deduction, 2);
            $out[] = self::voucher($p->paid_date, 'salary', 'SAL-'.$p->id, ['en' => 'Salary '.$p->month.' — '.$p->name, 'bn' => 'বেতন '.$p->month.' — '.$p->name], [
                self::line(Chart::SALARIES, $net + $ded, 0), self::line(Chart::EMP_ADV, 0, $ded), self::line($p->method === 'bank' ? Chart::BANK : Chart::CASH, 0, $net),
            ]);
        }
        foreach ($adv as $a) {
            $amount = round((float) $a->amount, 2);
            $out[] = self::voucher($a->date, 'salary', 'ADV-'.$a->id, ['en' => 'Salary advance — '.$a->name, 'bn' => 'বেতন অগ্রিম — '.$a->name], [self::line(Chart::EMP_ADV, $amount, 0), self::line($a->method === 'bank' ? Chart::BANK : Chart::CASH, 0, $amount)]);
        }

        return array_values(array_filter($out));
    }

    /** the cash ledger: money the owner puts in or takes out, and what moves between the drawer and the bank */
    private static function cashEntries(array $shopIds, string $from, string $to): array
    {
        $rows = self::between(DB::table('cash_transactions as t')->whereIn('t.shop_id', $shopIds), 't.date', $from, $to)->select('t.id', 't.date', 't.type', 't.amount', 't.note')->orderBy('t.id')->get();

        return $rows->map(function ($t) {
            $a = round((float) $t->amount, 2);
            $lines = match ($t->type) {
                'deposit' => [self::line(Chart::CASH, $a, 0), self::line(Chart::DEPOSITS, 0, $a)],
                'withdraw' => [self::line(Chart::DRAWINGS, $a, 0), self::line(Chart::CASH, 0, $a)],
                'cash_to_bank' => [self::line(Chart::BANK, $a, 0), self::line(Chart::CASH, 0, $a)],
                'bank_to_cash' => [self::line(Chart::CASH, $a, 0), self::line(Chart::BANK, 0, $a)],
                default => [], // bank to bank changes no account here (both sit in "bank")
            };

            return self::voucher($t->date, 'cash-entry', 'CT-'.$t->id, ['en' => ['deposit' => 'Money put in', 'withdraw' => 'Money taken out', 'cash_to_bank' => 'Cash to bank', 'bank_to_cash' => 'Bank to cash'][$t->type] ?? $t->type,
                'bn' => ['deposit' => 'মালিক টাকা জমা দিয়েছেন', 'withdraw' => 'মালিক টাকা তুলেছেন', 'cash_to_bank' => 'ক্যাশ থেকে ব্যাংকে', 'bank_to_cash' => 'ব্যাংক থেকে ক্যাশে'][$t->type] ?? $t->type], $lines);
        })->filter()->values()->all();
    }

    private static function partners(array $shopIds, string $from, string $to): array
    {
        $rows = self::between(DB::table('partner_transactions as t')->join('partners as p', 'p.id', '=', 't.partner_id')->whereIn('t.shop_id', $shopIds), 't.date', $from, $to)
            ->select('t.id', 't.date', 't.type', 't.amount', 't.method', 'p.name')->orderBy('t.id')->get();

        return $rows->map(function ($t) {
            $a = round((float) $t->amount, 2);
            $money = $t->method === 'bank' ? Chart::BANK : Chart::CASH;

            return self::voucher($t->date, 'partner', 'PT-'.$t->id, ['en' => ($t->type === 'investment' ? 'Capital put in by ' : 'Withdrawn by ').$t->name, 'bn' => ($t->type === 'investment' ? 'পার্টনারের পুঁজি জমা — ' : 'পার্টনারের উত্তোলন — ').$t->name], $t->type === 'investment'
                ? [self::line($money, $a, 0), self::line(Chart::CAPITAL, 0, $a)]
                : [self::line(Chart::DRAWINGS, $a, 0), self::line($money, 0, $a)]);
        })->filter()->values()->all();
    }

    private static function loans(array $shopIds, string $from, string $to): array
    {
        $out = [];
        $loans = self::between(DB::table('loans as l')->whereIn('l.shop_id', $shopIds), 'l.date', $from, $to)->select('l.id', 'l.date', 'l.type', 'l.principal', 'l.method', 'l.party_name')->orderBy('l.id')->get();
        foreach ($loans as $l) {
            $a = round((float) $l->principal, 2);
            $money = $l->method === 'bank' ? Chart::BANK : Chart::CASH;
            $out[] = self::voucher($l->date, 'loan', 'LN-'.$l->id, ['en' => ($l->type === 'taken' ? 'Loan taken from ' : 'Loan given to ').$l->party_name, 'bn' => ($l->type === 'taken' ? 'ধার নেওয়া — ' : 'ধার দেওয়া — ').$l->party_name], $l->type === 'taken'
                ? [self::line($money, $a, 0), self::line(Chart::LOANS_TAKEN, 0, $a)]
                : [self::line(Chart::LOANS_GIVEN, $a, 0), self::line($money, 0, $a)]);
        }
        $pays = self::between(DB::table('loan_payments as p')->join('loans as l', 'l.id', '=', 'p.loan_id')->whereIn('p.shop_id', $shopIds), 'p.date', $from, $to)
            ->select('p.id', 'p.date', 'p.amount', 'p.method', 'l.type', 'l.party_name')->orderBy('p.id')->get();
        foreach ($pays as $p) {
            $a = round((float) $p->amount, 2);
            $money = $p->method === 'bank' ? Chart::BANK : Chart::CASH;
            $out[] = self::voucher($p->date, 'loan', 'LP-'.$p->id, ['en' => ($p->type === 'taken' ? 'Loan repaid to ' : 'Loan repayment from ').$p->party_name, 'bn' => ($p->type === 'taken' ? 'ধার পরিশোধ — ' : 'ধার ফেরত পাওয়া — ').$p->party_name], $p->type === 'taken'
                ? [self::line(Chart::LOANS_TAKEN, $a, 0), self::line($money, 0, $a)]
                : [self::line($money, $a, 0), self::line(Chart::LOANS_GIVEN, 0, $a)]);
        }

        return array_values(array_filter($out));
    }

    /** a courier hands over the cash it collected: the receivable clears, only what was received reaches the drawer, a shortfall is a loss */
    private static function couriers(array $shopIds, string $from, string $to): array
    {
        $rows = DB::table('courier_settlements as s')->join('couriers as c', 'c.id', '=', 's.courier_id')->whereIn('s.shop_id', $shopIds)
            ->whereDate('s.settled_at', '>=', $from)->whereDate('s.settled_at', '<=', $to)
            ->selectRaw('s.id, s.settled_at, s.expected_amount, s.received_amount, c.name')->orderBy('s.id')->get();

        return $rows->map(function ($s) {
            $expected = round((float) $s->expected_amount, 2);
            $received = round((float) $s->received_amount, 2);

            return self::voucher((string) $s->settled_at, 'courier-settlement', 'CS-'.$s->id, ['en' => 'COD handed over by '.$s->name, 'bn' => 'কুরিয়ারের COD জমা — '.$s->name], [
                self::line(Chart::CASH, $received, 0), self::line(Chart::COURIER_SHORT, max(0.0, $expected - $received), 0),
                self::line(Chart::COD, 0, $expected), self::line(Chart::OTHER_INCOME, 0, max(0.0, $received - $expected)),
            ]);
        })->filter()->values()->all();
    }

    private static function damages(array $shopIds, string $from, string $to): array
    {
        $rows = self::between(DB::table('damages as d')->whereIn('d.shop_id', $shopIds), 'd.date', $from, $to)->select('d.id', 'd.date', 'd.loss', 'd.reason')->orderBy('d.id')->get();

        return $rows->map(function ($d) {
            $a = round((float) $d->loss, 2);

            return self::voucher($d->date, 'damage', 'DM-'.$d->id, ['en' => 'Damaged / written off'.($d->reason ? ' — '.$d->reason : ''), 'bn' => 'নষ্ট / বাতিল মাল'.($d->reason ? ' — '.$d->reason : '')], [self::line(Chart::WASTAGE, $a, 0), self::line(Chart::INV_GOODS, 0, $a)]);
        })->filter()->values()->all();
    }

    private static function ingredientWaste(array $shopIds, string $from, string $to): array
    {
        $rows = self::between(DB::table('ingredient_wastes as w')->whereIn('w.shop_id', $shopIds), 'w.date', $from, $to)->select('w.id', 'w.date', 'w.loss', 'w.ingredient_name', 'w.reason')->orderBy('w.id')->get();

        return $rows->map(function ($w) {
            $a = round((float) $w->loss, 2);

            return self::voucher($w->date, 'wastage', 'WS-'.$w->id, ['en' => 'Ingredient wasted — '.$w->ingredient_name, 'bn' => 'কাঁচামাল নষ্ট — '.$w->ingredient_name], [self::line(Chart::WASTAGE, $a, 0), self::line(Chart::INV_ING, 0, $a)]);
        })->filter()->values()->all();
    }
}
