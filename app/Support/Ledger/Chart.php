<?php

namespace App\Support\Ledger;

/**
 * The chart of accounts of the derived double-entry books (owner decision 2026-12-02: "do it the way other restaurant systems do").
 *
 * Fixed accounts have a fixed code; a restaurant's expense accounts are its own expense categories (Rent, Gas, Packaging …), keyed by
 * the category's NAME so a business with several branches gets one account per name, and numbered from 6100 in name order.
 *
 * type: asset | liability | equity | income | expense. Every account has a normal side: debit for assets and expenses, credit for
 * liabilities, equity and income — except the contra accounts (sales discounts, sales returns), income-type but debit-normal.
 */
final class Chart
{
    public const CASH = '1010';

    public const BANK = '1020';

    public const AR = '1100';

    public const COD = '1110';

    public const INV_GOODS = '1200';

    public const INV_ING = '1210';

    public const IN_TRANSIT = '1220';

    public const EMP_ADV = '1300';

    public const LOANS_GIVEN = '1400';

    public const AP = '2010';

    public const CUST_ADV = '2020';

    public const ONLINE_ADV = '2030';

    public const VAT = '2040';

    public const SERVICE = '2050';

    public const LOANS_TAKEN = '2100';

    public const CAPITAL = '3010';

    public const DRAWINGS = '3020';

    public const DEPOSITS = '3030';

    public const OPENING_EQ = '3090';

    public const SALES_COUNTER = '4010';

    public const SALES_ONLINE = '4020';

    public const DISCOUNTS = '4090';

    public const RETURNS = '4100';

    public const OTHER_INCOME = '4200';

    public const COGS = '5010';

    public const WASTAGE = '5020';

    public const COURIER_SHORT = '5030';

    public const UNSTOCKED = '5040';

    public const SALARIES = '5100';

    public const EXPENSE_OTHER = '6990';

    /** @return array<string,array{bn:string,en:string,type:string,contra?:bool,note?:string}> */
    public static function fixed(): array
    {
        return [
            self::CASH => ['bn' => 'হাতে নগদ ক্যাশ', 'en' => 'Cash in hand', 'type' => 'asset'],
            self::BANK => ['bn' => 'ব্যাংক ও মোবাইল ব্যাংকিং', 'en' => 'Bank & mobile banking', 'type' => 'asset'],
            self::AR => ['bn' => 'কাস্টমারের কাছে পাওনা', 'en' => 'Receivable from customers', 'type' => 'asset'],
            self::COD => ['bn' => 'কুরিয়ার/রাইডারের কাছে পাওনা (COD)', 'en' => 'Receivable from couriers / riders (COD)', 'type' => 'asset'],
            self::INV_GOODS => ['bn' => 'স্টক — খাবার/পণ্য', 'en' => 'Inventory — dishes & goods', 'type' => 'asset'],
            self::INV_ING => ['bn' => 'স্টক — কাঁচামাল', 'en' => 'Inventory — ingredients', 'type' => 'asset'],
            self::IN_TRANSIT => ['bn' => 'পথে থাকা মাল (ডেলিভারির আগে)', 'en' => 'Goods out for delivery (online orders not delivered yet)', 'type' => 'asset'],
            self::EMP_ADV => ['bn' => 'কর্মচারীর অগ্রিম', 'en' => 'Employee advances', 'type' => 'asset'],
            self::LOANS_GIVEN => ['bn' => 'ধার দেওয়া (পাওনা)', 'en' => 'Loans given (receivable)', 'type' => 'asset'],
            self::AP => ['bn' => 'সাপ্লায়ারকে দেনা', 'en' => 'Payable to suppliers', 'type' => 'liability'],
            self::CUST_ADV => ['bn' => 'কাস্টমারের অগ্রিম / ক্রেডিট', 'en' => 'Customer advances & credits', 'type' => 'liability'],
            self::ONLINE_ADV => ['bn' => 'অনলাইন অর্ডারের অগ্রিম (ডেলিভারির আগে)', 'en' => 'Prepaid online orders (not delivered yet)', 'type' => 'liability'],
            self::VAT => ['bn' => 'ভ্যাট (সরকারকে দেয়)', 'en' => 'VAT payable', 'type' => 'liability'],
            self::SERVICE => ['bn' => 'সার্ভিস/ডেলিভারি চার্জ (আদায়কৃত)', 'en' => 'Service & delivery charges collected', 'type' => 'liability', 'note' => 'not profit in this app'],
            self::LOANS_TAKEN => ['bn' => 'ধার নেওয়া (দেনা)', 'en' => 'Loans taken (payable)', 'type' => 'liability'],
            self::CAPITAL => ['bn' => 'মালিকের পুঁজি', 'en' => "Owner's capital", 'type' => 'equity'],
            self::DRAWINGS => ['bn' => 'মালিকের উত্তোলন', 'en' => "Owner's drawings", 'type' => 'equity', 'contra' => true],
            self::DEPOSITS => ['bn' => 'মালিকের অন্যান্য জমা', 'en' => "Owner's other deposits", 'type' => 'equity'],
            self::OPENING_EQ => ['bn' => 'শুরুর/মিলানো ইকুইটি (বালান্সিং)', 'en' => 'Opening balance equity (balancing figure)', 'type' => 'equity'],
            self::SALES_COUNTER => ['bn' => 'বিক্রি — ডাইন-ইন ও টেকঅ্যাওয়ে', 'en' => 'Sales — dine-in & takeaway', 'type' => 'income'],
            self::SALES_ONLINE => ['bn' => 'বিক্রি — অনলাইন ও ডেলিভারি', 'en' => 'Sales — online & delivery', 'type' => 'income'],
            self::DISCOUNTS => ['bn' => 'বিক্রির ডিসকাউন্ট', 'en' => 'Sales discounts', 'type' => 'income', 'contra' => true],
            self::RETURNS => ['bn' => 'বিক্রি ফেরত / রিফান্ড', 'en' => 'Sales returns & refunds', 'type' => 'income', 'contra' => true],
            self::OTHER_INCOME => ['bn' => 'অন্যান্য আয়', 'en' => 'Other income', 'type' => 'income'],
            self::COGS => ['bn' => 'বিক্রীত খাবার/পণ্যের খরচ (COGS)', 'en' => 'Cost of goods sold', 'type' => 'expense'],
            self::WASTAGE => ['bn' => 'নষ্ট / ক্ষতি', 'en' => 'Damage & wastage', 'type' => 'expense'],
            self::COURIER_SHORT => ['bn' => 'কুরিয়ারের কম জমা', 'en' => 'Courier shortage', 'type' => 'expense'],
            self::UNSTOCKED => ['bn' => 'ক্রয় (স্টকে ওঠেনি)', 'en' => 'Purchases not added to stock', 'type' => 'expense'],
            self::SALARIES => ['bn' => 'বেতন ও ভাতা', 'en' => 'Salaries & wages', 'type' => 'expense'],
            self::EXPENSE_OTHER => ['bn' => 'খরচ — ক্যাটাগরি ছাড়া', 'en' => 'Expenses — uncategorised', 'type' => 'expense'],
        ];
    }

    /** the account key an expense category's name gets (same name in two branches = one account) */
    public static function expenseKey(?string $name): string
    {
        $n = trim((string) $name);

        return $n === '' ? self::EXPENSE_OTHER : 'exp:'.mb_strtolower($n);
    }

    public static function isExpenseKey(string $code): bool
    {
        return str_starts_with($code, 'exp:');
    }

    /** debit-normal accounts: assets, expenses and the contra accounts */
    public static function debitNormal(array $meta): bool
    {
        return in_array($meta['type'], ['asset', 'expense'], true) || ! empty($meta['contra']);
    }

    /** accounts whose balance is a position (an anchor can place it today); the rest (income, expense, VAT, drawings …) are period activity */
    public static function anchored(): array
    {
        return [self::CASH, self::BANK, self::AR, self::COD, self::INV_GOODS, self::INV_ING, self::IN_TRANSIT, self::EMP_ADV, self::LOANS_GIVEN, self::AP, self::CUST_ADV, self::ONLINE_ADV, self::LOANS_TAKEN, self::CAPITAL];
    }
}
