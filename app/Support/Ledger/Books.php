<?php

namespace App\Support\Ledger;

use App\Support\Reports;
use Illuminate\Support\Facades\DB;

/**
 * The derived double-entry books for one or several shops: trial balance, general ledger, party ledgers, cash flow and the check
 * against the Reports page. Everything is read from Journal (the shop's own records as vouchers) and Anchors (where the books
 * stand today).
 *
 * HOW A BALANCE ON ANY DAY IS KNOWN — the app keeps running balances, not dated books, so the balance of a position account (cash, bank,
 * what customers owe …) on a past day is today's recorded balance with every movement since that day taken back out:
 *
 *     balance(day) = balance(today) − (movements after that day)
 *
 * so the books agree with the recorded balances today by construction, and an account's opening balance is whatever the movements
 * leave. The accounts that are not positions (sales, expenses, VAT collected, owner's drawings …) start the period at zero. What
 * makes the trial balance add up is ONE labelled line — "Opening balance equity (balancing figure)" — it holds everything from before
 * the period (and anything the app never recorded as a movement); it is shown, never hidden.
 */
final class Books
{
    /**
     * What the books do not read yet (or read only roughly) — shown beside the chart so nobody assumes more than there is. Whatever the books
     * miss never disappears: the recorded balances are the fixed points, so it lands in an account's opening balance and, in the end, in the
     * one labelled balancing line.
     */
    public static function notCovered(): array
    {
        return [
            ['bn' => 'ভাড়া (rental), কিস্তি, সার্ভিস/মেরামত টিকেট ও রিজার্ভেশন অগ্রিম — এগুলোর টাকা এখনও এই বইয়ে নেই', 'en' => 'Rentals, instalment plans, service / repair tickets and reservation advances are not in these books yet'],
            ['bn' => 'পণ্য স্টক-ইন ও ওপেনিং স্টক স্ক্রিনে সাপ্লায়ারকে দেওয়া টাকা (নগদ / ব্যাংক / বাকি) ২০২৬-১২-০৫ থেকে বইয়ে আসে। তার আগের টাকা, আর সাপ্লায়ার/পেমেন্ট ছাড়া বসানো স্টক (নতুন আর্টিকেল, ওপেনিং স্টক) স্টকের শুরুর ব্যালান্সে থাকে', 'en' => 'What is paid to a supplier on the stock-in and opening-stock screens (cash, bank or on credit) is in the books from 2026-12-05. Earlier payments, and stock added with no supplier or payment (new articles, opening stock), sit in the opening balance of the stock'],
            ['bn' => 'স্টক কাউন্টে মেলানো, হাতে বদলানো স্টক ও এক শাখা থেকে অন্য শাখায় পাঠানো স্টক — স্টকের অঙ্ক বদলায় কিন্তু লাভে ধরা হয় না (রিপোর্টের মতোই)', 'en' => 'Stock-count corrections, stock edited by hand and stock sent between branches change the stock figure but not the profit, as in the Reports'],
            ['bn' => 'কাস্টমার/সাপ্লায়ার খোলার সময় দেওয়া আগের বাকি — অ্যাকাউন্টের শুরুর ব্যালান্সে থাকে', 'en' => "A customer's or supplier's balance entered when they were created sits in the account's opening balance"],
            ['bn' => 'কুরিয়ার চার্জ অ্যাপে টাকা হিসেবে লেখা হয় না, তাই এখানেও নেই', 'en' => 'Courier charges are not recorded as money in the app, so they are not here either'],
            ['bn' => 'বাতিল করা বিল ধরা হয়নি (রিপোর্টের মতোই); অনলাইন অর্ডার ডেলিভারির আগে বিক্রি নয় — তখন শুধু পাওয়া অগ্রিম আলাদা দায় আর পথে থাকা মাল আলাদা সম্পদ', 'en' => 'Voided bills are left out (as in the Reports); an online order is a sale once delivered — until then the money received is a separate liability and the goods on the way a separate asset'],
            ['bn' => 'অ্যাপ যেখানে লেখে না যে টাকা বাকি থেকে কাটা হলো নাকি হাত থেকে দেওয়া হলো (এক্সচেঞ্জে ফেরত, বিল বাছাই ছাড়া বাকি আদায়ের পর বিল বাতিল) — তার ফারাক শুরুর ব্যালান্সে দেখা যায়', 'en' => 'Where the app does not record whether money was set against a due or paid out (change on an exchange, a bill voided after a collection taken without choosing it) the difference shows in the opening balances'],
        ];
    }

    /** the code each account is shown with: fixed codes as they are, an expense category numbered from 6100 in name order */
    public static function displayCodes(array $accounts): array
    {
        $names = [];
        foreach ($accounts as $code => $meta) {
            $code = (string) $code;
            if (Chart::isExpenseKey($code)) {
                $names[$code] = mb_strtolower((string) ($meta['bn'] ?? $code));
            }
        }
        asort($names);
        $out = [];
        foreach (array_keys($accounts) as $code) {
            $out[$code] = (string) $code;
        }
        $n = 0;
        foreach (array_keys($names) as $code) {
            $out[$code] = (string) (6100 + 10 * $n++);
        }

        return $out;
    }

    /** natural-side movement of one account from a voucher line */
    private static function natural(array $meta, array $l): float
    {
        return Chart::debitNormal($meta) ? round($l['dr'] - $l['cr'], 2) : round($l['cr'] - $l['dr'], 2);
    }

    /**
     * Trial balance of the period: for every account its opening balance, the period's debits and credits and the closing balance.
     *
     * @param  array<int>  $shopIds
     * @return array{rows: array<int,array<string,mixed>>, plug: float, from: string, to: string, vouchers: int, unbalanced: int}
     */
    public static function trial(array $shopIds, string $from, string $to): array
    {
        [$from, $to] = $from > $to ? [$to, $from] : [$from, $to];
        $today = now()->toDateString();
        $book = Journal::build($shopIds, $from, max($to, $today));
        $accounts = $book['accounts'];
        $anchors = Anchors::today($shopIds);
        $anchored = Chart::anchored();

        $dr = [];
        $cr = [];
        $after = [];
        $inPeriod = 0;
        $unbalanced = 0;
        foreach ($book['vouchers'] as $v) {
            $d = array_sum(array_column($v['lines'], 'dr'));
            $c = array_sum(array_column($v['lines'], 'cr'));
            if (abs($d - $c) > 0.005) {
                $unbalanced++;
            }
            $period = $v['date'] <= $to;
            $inPeriod += $period ? 1 : 0;
            foreach ($v['lines'] as $l) {
                $meta = $accounts[$l['a']] ?? ['type' => 'expense'];
                if ($period) {
                    $dr[$l['a']] = ($dr[$l['a']] ?? 0.0) + $l['dr'];
                    $cr[$l['a']] = ($cr[$l['a']] ?? 0.0) + $l['cr'];
                } else {
                    $after[$l['a']] = ($after[$l['a']] ?? 0.0) + self::natural($meta, $l);
                }
            }
        }

        $rows = [];
        $netDrOpening = 0.0;
        foreach ($accounts as $code => $meta) {
            $code = (string) $code; // PHP turns a numeric-string key such as '1010' into an int: read it back as a string
            if ($code === Chart::OPENING_EQ) {
                continue;
            }
            $periodNat = Chart::debitNormal($meta) ? round(($dr[$code] ?? 0) - ($cr[$code] ?? 0), 2) : round(($cr[$code] ?? 0) - ($dr[$code] ?? 0), 2);
            if (in_array($code, $anchored, true)) {
                $closing = round(($anchors[$code] ?? 0.0) - ($after[$code] ?? 0.0), 2);
                $opening = round($closing - $periodNat, 2);
            } else {
                $opening = 0.0;
                $closing = $periodNat;
            }
            $netDrOpening += Chart::debitNormal($meta) ? $opening : -$opening;
            $rows[] = ['code' => $code, 'meta' => $meta, 'opening' => $opening, 'dr' => round($dr[$code] ?? 0.0, 2), 'cr' => round($cr[$code] ?? 0.0, 2), 'closing' => $closing];
        }
        // the one balancing line: everything before the period, and anything the app never recorded as a movement
        $plug = round($netDrOpening, 2); // natural (credit) side
        $rows[] = ['code' => Chart::OPENING_EQ, 'meta' => $accounts[Chart::OPENING_EQ], 'opening' => $plug, 'dr' => 0.0, 'cr' => 0.0, 'closing' => $plug];

        // in the order of the codes the screen shows (an expense category is numbered from 6100 in name order)
        $display = self::displayCodes($accounts);
        usort($rows, fn ($a, $b) => strcmp((string) $display[$a['code']], (string) $display[$b['code']]));

        return ['rows' => $rows, 'plug' => $plug, 'from' => $from, 'to' => $to, 'vouchers' => $inPeriod, 'unbalanced' => $unbalanced];
    }

    /**
     * One account's ledger for the period: the opening balance, every line that touched it with the running balance, the closing balance.
     * With $party ('c:12' a customer, 's:5' a supplier) only that party's lines are shown — the customer's / supplier's own statement.
     *
     * @param  array<int>  $shopIds
     * @return array<string,mixed>
     */
    public static function ledger(array $shopIds, string $from, string $to, string $code, ?string $party = null): array
    {
        [$from, $to] = $from > $to ? [$to, $from] : [$from, $to];
        $today = now()->toDateString();
        $book = Journal::build($shopIds, $from, max($to, $today));
        $meta = $book['accounts'][$code] ?? Chart::fixed()[$code] ?? ['bn' => $code, 'en' => $code, 'type' => 'asset'];
        $matches = fn (array $l) => $party === null || ($l['party'] && $l['party']['t'].':'.$l['party']['id'] === $party);

        $rows = [];
        $periodNat = 0.0;
        $afterNat = 0.0;
        foreach ($book['vouchers'] as $v) {
            foreach ($v['lines'] as $l) {
                if ($l['a'] !== $code || ! $matches($l)) {
                    continue;
                }
                $nat = self::natural($meta, $l);
                if ($v['date'] > $to) {
                    $afterNat += $nat;

                    continue;
                }
                $periodNat += $nat;
                $rows[] = ['date' => $v['date'], 'ref' => $v['ref'], 'type' => $v['type'], 'memo' => $v['memo'], 'memo_bn' => $v['memo_bn'], 'dr' => $l['dr'], 'cr' => $l['cr'], 'nat' => $nat, 'party' => $l['party']['name'] ?? null];
            }
        }

        $anchor = null;
        if ($party !== null) {
            [$t, $id] = array_pad(explode(':', $party, 2), 2, null);
            // only a party of the chosen shops: a forged id of another business reads as nothing
            $anchor = $t === 'c'
                ? (float) DB::table('customers')->whereIn('shop_id', $shopIds)->where('id', (int) $id)->value('due')
                : (float) DB::table('suppliers')->whereIn('shop_id', $shopIds)->where('id', (int) $id)->value('payable');
        } elseif (in_array($code, Chart::anchored(), true)) {
            $anchor = Anchors::today($shopIds)[$code] ?? 0.0;
        }
        if ($anchor !== null) {
            $closing = round($anchor - $afterNat, 2);
            $opening = round($closing - $periodNat, 2);
        } else {
            $opening = 0.0;
            $closing = round($periodNat, 2);
        }
        $run = $opening;
        foreach ($rows as &$r) {
            $run = round($run + $r['nat'], 2);
            $r['balance'] = $run;
        }
        unset($r);

        return ['meta' => $meta, 'opening' => $opening, 'closing' => $closing, 'rows' => $rows, 'dr' => round(array_sum(array_column($rows, 'dr')), 2), 'cr' => round(array_sum(array_column($rows, 'cr')), 2), 'anchored' => $anchor !== null];
    }

    /**
     * Cash flow of the period for cash and bank together (and each): what came in and went out, by what it was for, grouped into
     * operating and financing, with the opening and closing balance.
     *
     * @param  array<int>  $shopIds
     * @return array<string,mixed>
     */
    public static function cashFlow(array $shopIds, string $from, string $to): array
    {
        [$from, $to] = $from > $to ? [$to, $from] : [$from, $to];
        $today = now()->toDateString();
        $book = Journal::build($shopIds, $from, max($to, $today));
        $anchors = Anchors::today($shopIds);

        $groups = []; // key => ['section','label','cash','bank','order']
        $afterCash = 0.0;
        $afterBank = 0.0;
        $label = [
            'sales' => ['operating', 1, 'Sales received', 'বিক্রি থেকে প্রাপ্ত'], 'online-pending' => ['operating', 1, 'Sales received', 'বিক্রি থেকে প্রাপ্ত'], 'credit-sale' => ['operating', 1, 'Sales received', 'বিক্রি থেকে প্রাপ্ত'],
            'collection' => ['operating', 2, 'Collected from customers (dues)', 'কাস্টমারের বাকি আদায়'], 'courier-settlement' => ['operating', 3, 'Courier COD received', 'কুরিয়ারের COD জমা'],
            'return' => ['operating', 4, 'Refunds to customers', 'কাস্টমারকে ফেরত'], 'exchange-change' => ['operating', 4, 'Refunds to customers', 'কাস্টমারকে ফেরত'], 'purchase' => ['operating', 5, 'Purchases paid', 'ক্রয়ে পরিশোধ'], 'stock-in' => ['operating', 5, 'Purchases paid', 'ক্রয়ে পরিশোধ'],
            'supplier-payment' => ['operating', 6, 'Paid to suppliers', 'সাপ্লায়ারকে পরিশোধ'], 'supplier-return' => ['operating', 7, 'Received for goods returned to suppliers', 'সাপ্লায়ারকে ফেরত দেওয়া মালের টাকা'],
            'salary' => ['operating', 9, 'Salaries & advances paid', 'বেতন ও অগ্রিম'],
        ];
        foreach ($book['vouchers'] as $v) {
            $cash = 0.0;
            $bank = 0.0;
            foreach ($v['lines'] as $l) {
                if ($l['a'] === Chart::CASH) {
                    $cash += round($l['dr'] - $l['cr'], 2);
                } elseif ($l['a'] === Chart::BANK) {
                    $bank += round($l['dr'] - $l['cr'], 2);
                }
            }
            if ($cash == 0.0 && $bank == 0.0) {
                continue;
            }
            if ($v['date'] > $to) {
                $afterCash += $cash;
                $afterBank += $bank;

                continue;
            }
            if ($v['type'] === 'expense') {
                $name = explode(' — ', $v['memo'])[0]; // the voucher's memo starts with its category (English name, else the saved one)
                $nameBn = explode(' — ', $v['memo_bn'])[0];
                [$section, $order, $en, $bn] = ['operating', 8, 'Expense: '.$name, 'খরচ: '.$nameBn];
                $key = 'expense:'.$nameBn;
            } elseif ($v['type'] === 'cash-entry') {
                $deposit = str_contains($v['memo'], 'put in');
                $withdraw = str_contains($v['memo'], 'taken out');
                if (! $deposit && ! $withdraw) {
                    continue; // cash to bank and back: nets to zero across the two
                }
                [$section, $order, $en, $bn] = ['financing', 1, $deposit ? 'Owner put money in' : 'Owner took money out', $deposit ? 'মালিক টাকা জমা দিয়েছেন' : 'মালিক টাকা তুলেছেন'];
                $key = 'cash-entry:'.($deposit ? 'in' : 'out');
            } elseif ($v['type'] === 'partner') {
                [$section, $order, $en, $bn] = ['financing', 2, 'Partners: capital in / out', 'পার্টনারের পুঁজি জমা / উত্তোলন'];
                $key = 'partner';
            } elseif ($v['type'] === 'loan') {
                [$section, $order, $en, $bn] = ['financing', 3, 'Loans: taken, given and repaid', 'ধার: নেওয়া, দেওয়া ও পরিশোধ'];
                $key = 'loan';
            } elseif (isset($label[$v['type']])) {
                [$section, $order, $en, $bn] = $label[$v['type']];
                $key = in_array($v['type'], ['credit-sale', 'online-pending'], true) ? 'sales' : ($v['type'] === 'exchange-change' ? 'return' : $v['type']);
            } else {
                [$section, $order, $en, $bn] = ['operating', 10, 'Other', 'অন্যান্য'];
                $key = 'other';
            }
            $groups[$key] ??= ['section' => $section, 'order' => $order, 'en' => $en, 'bn' => $bn, 'cash' => 0.0, 'bank' => 0.0];
            $groups[$key]['cash'] += $cash;
            $groups[$key]['bank'] += $bank;
        }

        $closingCash = round(($anchors[Chart::CASH] ?? 0.0) - $afterCash, 2);
        $closingBank = round(($anchors[Chart::BANK] ?? 0.0) - $afterBank, 2);
        $netCash = round(array_sum(array_column($groups, 'cash')), 2);
        $netBank = round(array_sum(array_column($groups, 'bank')), 2);
        // cash-to-bank transfers (and back) are not in the groups, yet they move cash and bank by equal and opposite amounts: put them back
        $transferCash = 0.0;
        $transferBank = 0.0;
        foreach ($book['vouchers'] as $v) {
            if ($v['type'] === 'cash-entry' && $v['date'] <= $to && ! str_contains($v['memo'], 'put in') && ! str_contains($v['memo'], 'taken out')) {
                foreach ($v['lines'] as $l) {
                    $transferCash += $l['a'] === Chart::CASH ? round($l['dr'] - $l['cr'], 2) : 0.0;
                    $transferBank += $l['a'] === Chart::BANK ? round($l['dr'] - $l['cr'], 2) : 0.0;
                }
            }
        }
        usort($groups, fn ($a, $b) => [$a['section'] === 'operating' ? 0 : 1, $a['order'], $a['en']] <=> [$b['section'] === 'operating' ? 0 : 1, $b['order'], $b['en']]);

        return [
            'groups' => array_values($groups), 'transfer' => ['cash' => round($transferCash, 2), 'bank' => round($transferBank, 2)],
            'net' => ['cash' => round($netCash + $transferCash, 2), 'bank' => round($netBank + $transferBank, 2)],
            'opening' => ['cash' => round($closingCash - $netCash - $transferCash, 2), 'bank' => round($closingBank - $netBank - $transferBank, 2)],
            'closing' => ['cash' => $closingCash, 'bank' => $closingBank],
        ];
    }

    /**
     * The books against the Reports page: the ledger's net profit for the period and the Reports' net profit, with every reason they
     * can differ listed — and what is left after those reasons ("unexplained") which must be zero.
     *
     * @param  array<int>  $shopIds
     * @return array<string,mixed>
     */
    public static function check(array $shopIds, string $from, string $to): array
    {
        $trial = self::trial($shopIds, $from, $to);
        $by = collect($trial['rows'])->keyBy('code');
        $nat = fn (string $code) => (float) ($by[$code]['closing'] ?? 0.0);

        $income = $nat(Chart::SALES_COUNTER) + $nat(Chart::SALES_ONLINE) + $nat(Chart::OTHER_INCOME) - $nat(Chart::DISCOUNTS) - $nat(Chart::RETURNS);
        $costs = $nat(Chart::COGS) + $nat(Chart::WASTAGE) + $nat(Chart::COURIER_SHORT) + $nat(Chart::UNSTOCKED) + $nat(Chart::SALARIES);
        foreach ($trial['rows'] as $r) {
            if (Chart::isExpenseKey($r['code']) || $r['code'] === Chart::EXPENSE_OTHER) {
                $costs += $r['closing'];
            }
        }
        $ledgerNet = round($income - $costs, 2);
        $reports = Reports::combinedRangeStats($shopIds, $trial['from'], $trial['to']);

        $items = [
            ['key' => 'vat', 'bn' => 'ভ্যাট আদায় — রিপোর্ট এটাকে লাভে ধরে, বইয়ে এটা সরকারের পাওনা', 'en' => 'VAT collected — the Reports count it as profit, the books as owed to the government', 'amount' => -$nat(Chart::VAT)],
            ['key' => 'unstocked', 'bn' => 'ক্রয়, যা স্টকে ওঠেনি — রিপোর্টের লাভে ধরা হয় না', 'en' => 'Purchases that added no stock — not in the Reports profit', 'amount' => -$nat(Chart::UNSTOCKED)],
            ['key' => 'courier', 'bn' => 'কুরিয়ারের কম/বেশি জমা — রিপোর্টে নেই', 'en' => 'Courier shortage / overage — not in the Reports', 'amount' => $nat(Chart::OTHER_INCOME) - $nat(Chart::COURIER_SHORT)],
        ];
        $reportsNet = (float) $reports['grossProfit'] - (float) $reports['exp'] - (float) $reports['dmg'];
        $expected = round($reportsNet + array_sum(array_column($items, 'amount')), 2);

        return ['reports_net' => round($reportsNet, 2), 'items' => $items, 'expected' => $expected, 'ledger_net' => $ledgerNet, 'unexplained' => round($ledgerNet - $expected, 2), 'trial' => $trial];
    }
}
