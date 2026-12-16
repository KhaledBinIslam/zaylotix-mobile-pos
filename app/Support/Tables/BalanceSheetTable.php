<?php

namespace App\Support\Tables;

use App\Models\Customer;
use App\Models\OnlineOrder;
use App\Models\Purchase;
use App\Models\Shop;
use App\Models\Supplier;
use App\Support\StockValuation;
use App\Support\Tenancy;
use Illuminate\Http\Request;

/**
 * The Balance Sheet of ONE branch, as of today: what the business owns against what it owes, and what is left for the owner.
 * The figures are the Accounts page's own (the same recorded cash and bank balances, the same stock valuation, the same customer
 * dues, courier COD and supplier payable, and — since the owner's decision of 2026-12-02 — a restaurant's raw-material stock): a
 * test holds the two equal.
 *
 * Honest about what it is: the app keeps running balances, not dated books, so this is a position for TODAY only (never "as of last
 * month"), and the owner's equity is the difference between owning and owing; the part of it that is not the capital put in is
 * shown as "retained profit and other" — the balancing figure — rather than pretending to a double-entry ledger that is not kept.
 */
class BalanceSheetTable extends StatementTable
{
    public function key(): string
    {
        return 'balance-sheet';
    }

    public function title(): array
    {
        return ['bn' => 'ব্যালেন্স শিট (আজকের অবস্থা)', 'en' => 'Balance Sheet (as of today)'];
    }

    public function description(): array
    {
        return ['bn' => 'কী আছে (ক্যাশ, ব্যাংক, স্টক, পাওনা) ও কী দেনা আছে — মালিকের হাতে নিট কত', 'en' => 'What the business owns and owes today — and what is left for the owner'];
    }

    public function note(): array
    {
        return [
            'bn' => 'শুধু আজকের অবস্থা — অ্যাপ প্রতিদিনের ব্যালেন্স রাখে, তাই পুরনো তারিখের ব্যালেন্স শিট বানানো যায় না। স্টক কেনা দামে ধরা। মালিকের পুঁজির বাইরের অংশ "জমানো মুনাফা ও অন্যান্য" হিসেবে মিলানো সংখ্যা।',
            'en' => 'Today only — the app keeps running balances, not dated books, so a past date cannot be rebuilt. Stock is valued at cost. The part of the owner\'s equity beyond the capital put in is shown as the balancing figure "retained profit and other".',
        ];
    }

    public function group(): string
    {
        return 'accounts';
    }

    public function permission(): ?string
    {
        return 'accounts';
    }

    public function feature(): ?string
    {
        return 'accounts';
    }

    public function singleBranch(): bool
    {
        return true;
    }

    public function columns(): array
    {
        return [
            ['key' => 'line', 'bn' => 'বিবরণ', 'en' => 'Line', 'type' => 'text'],
            ['key' => 'amount', 'bn' => 'টাকা', 'en' => 'Amount', 'type' => 'money'],
            ['key' => 'basis', 'bn' => 'কীভাবে ধরা', 'en' => 'Basis', 'type' => 'text'],
        ];
    }

    /**
     * The same arithmetic as AccountsController::index(), for one shop — every query below runs as that shop (the tenant scope and
     * the customers' business scope), then the previous tenant is put back.
     *
     * @return array<string,float>
     */
    public static function figures(int $shopId): array
    {
        $bound = app()->bound('currentShopId');
        $before = $bound ? app('currentShopId') : null;
        Tenancy::set($shopId);
        try {
            $shop = Shop::withoutGlobalScopes()->findOrFail($shopId);
            $stock = StockValuation::total($shopId);
            $ingredients = StockValuation::ingredients($shopId);
            $receivable = (float) Customer::sum('due');
            $cod = (float) OnlineOrder::where('status', 'delivered')->whereNull('cod_settled_at')->sum('cod_amount');
            $payable = (float) Supplier::sum('payable') + (float) Purchase::whereNull('supplier_id')->where('method', 'credit')->sum('amount');
        } finally {
            $bound ? Tenancy::set($before) : Tenancy::clear();
        }

        $cash = (float) $shop->cash_balance;
        $bank = (float) $shop->bank_balance;
        $assets = $cash + $bank + $stock + $ingredients + $receivable + $cod;
        $net = $assets - $payable;
        $capital = (float) $shop->capital;

        return [
            'cash' => $cash, 'bank' => $bank, 'stock' => $stock, 'ingredients' => $ingredients, 'receivable' => $receivable, 'cod' => $cod,
            'assets' => $assets, 'payable' => $payable, 'liabilities' => $payable, 'net' => $net, 'capital' => $capital, 'retained' => $net - $capital,
        ];
    }

    public function statement(array $shopIds, array $params, Request $request): array
    {
        $f = self::figures((int) $shopIds[0]);
        $L = fn (string $bn, string $en) => ['bn' => $bn, 'en' => $en];
        $line = fn (array $label, float $amount, string $basisBn, string $basisEn, int $indent = 1) => [
            '_indent' => $indent, 'line' => $label, 'amount' => round($amount, 2), 'basis' => $L($basisBn, $basisEn),
        ];

        $rows = [
            ['_kind' => 'head', 'line' => $L('সম্পদ (যা আছে)', 'Assets (what we own)')],
            $line($L('হাতে নগদ ক্যাশ', 'Cash in hand'), $f['cash'], 'অ্যাপে রেকর্ড করা ক্যাশ ব্যালেন্স', 'Recorded cash balance'),
            $line($L('ব্যাংক ও মোবাইল ব্যাংকিং', 'Bank & mobile banking'), $f['bank'], 'অ্যাপে রেকর্ড করা ব্যাংক ব্যালেন্স', 'Recorded bank balance'),
            $line($L('স্টক (খাবার/পণ্য) — কেনা দামে', 'Stock (dishes / products) at cost'), $f['stock'], 'হাতে থাকা পরিমাণ × কেনা দাম', 'Quantity on hand × cost'),
        ];
        if ($f['ingredients'] > 0) {
            $rows[] = $line($L('কাঁচামাল / উপাদানের স্টক', 'Ingredients (raw materials) in stock'), $f['ingredients'], 'হাতে থাকা পরিমাণ × কেনা দাম', 'Quantity on hand × cost');
        }
        $rows[] = $line($L('কাস্টমারের কাছে পাওনা', 'Owed by customers'), $f['receivable'], 'সব কাস্টমারের বাকি', 'Sum of customers\' dues');
        $rows[] = $line($L('কুরিয়ার/রাইডারের কাছে পাওনা (COD)', 'Owed by couriers / riders (COD)'), $f['cod'], 'ডেলিভারি হয়েছে, ক্যাশ এখনও জমা দেয়নি', 'Delivered, cash not yet handed over');
        $rows[] = ['_kind' => 'sub', 'line' => $L('মোট সম্পদ', 'Total assets'), 'amount' => round($f['assets'], 2)];

        $rows[] = ['_kind' => 'head', 'line' => $L('দায় (যা দেনা আছে)', 'Liabilities (what we owe)')];
        $rows[] = $line($L('সাপ্লায়ারকে দেনা', 'Owed to suppliers'), $f['payable'], 'সাপ্লায়ারদের বাকি + সাপ্লায়ার ছাড়া বাকি কেনা', 'Supplier balances + credit purchases with no supplier');
        $rows[] = ['_kind' => 'sub', 'line' => $L('মোট দায়', 'Total liabilities'), 'amount' => round($f['liabilities'], 2)];

        $rows[] = ['_kind' => 'total', 'line' => $L('মালিকের নিট সম্পদ (সম্পদ − দায়)', 'Owner\'s equity (assets − liabilities)'), 'amount' => round($f['net'], 2)];
        $rows[] = $line($L('মালিকের দেওয়া পুঁজি', 'Capital put in'), $f['capital'], 'সেটিংসে দেওয়া পুঁজি', 'Capital recorded for the shop');
        if (\App\Support\Reports::saleProfitOnly([(int) $shopIds[0]])) {
            $sales = (float) \App\Support\Reports::combinedRangeStats([(int) $shopIds[0]], '1970-01-01', now()->toDateString())['grossProfit'];
            $rows[] = $line($L('পণ্য বিক্রি করে লাভ', 'Profit from sales'), $sales, 'বিক্রি − কেনা দাম', 'Sales − cost of goods');
            $rows[] = $line($L('স্টক, খরচ, তোলা ও অন্যান্য (মিলানো সংখ্যা)', 'Stock, expenses, drawings and other (balancing figure)'), $f['retained'] - $sales, 'নিট সম্পদ − পুঁজি − বিক্রির লাভ', 'Equity − capital − profit from sales');
        } else {
            $rows[] = $line($L('জমানো মুনাফা ও অন্যান্য (মিলানো সংখ্যা)', 'Retained profit and other (balancing figure)'), $f['retained'], 'নিট সম্পদ − পুঁজি', 'Equity − capital');
        }

        return ['rows' => $rows];
    }
}
