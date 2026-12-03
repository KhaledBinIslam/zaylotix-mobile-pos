<?php

namespace App\Support\Tables;

use App\Support\Ledger\Books;
use App\Support\Ledger\Journal;
use Illuminate\Http\Request;

/**
 * The journal: every voucher of the period with its debit and credit lines. Counter and online bills of a day are one summary voucher
 * (a bill left on credit has a voucher of its own, with its customer); everything else is one voucher per record.
 */
class JournalEntriesTable extends LedgerTable
{
    private const CAP = 400;

    private const TYPES = [
        'sales' => ['বিক্রি (দিনের সারসংক্ষেপ)', 'Sales of the day'], 'online-pending' => ['অনলাইন অর্ডার (ডেলিভারির আগে)', 'Online orders (not delivered yet)'], 'credit-sale' => ['বাকিতে বিক্রি', 'Credit sale'], 'return' => ['ফেরত / রিফান্ড', 'Return / refund'], 'exchange-change' => ['এক্সচেঞ্জে ফেরত দেওয়া টাকা', 'Change paid back on exchange'], 'void-credit' => ['বাতিল বিলের স্টোর ক্রেডিট', 'Store credit from a voided bill'],
        'collection' => ['কাস্টমারের বাকি আদায়', 'Customer collection'], 'purchase' => ['ক্রয়', 'Purchase'], 'stock-in' => ['স্টক-ইন (মাল তোলা)', 'Stock received (stock-in screens)'], 'supplier-payment' => ['সাপ্লায়ারকে পরিশোধ', 'Supplier payment'],
        'supplier-return' => ['সাপ্লায়ারকে ফেরত', 'Supplier return'], 'expense' => ['খরচ', 'Expense'], 'salary' => ['বেতন / অগ্রিম', 'Salary / advance'],
        'cash-entry' => ['ক্যাশ লেজার এন্ট্রি', 'Cash ledger entry'], 'partner' => ['পার্টনার', 'Partner'], 'loan' => ['ধার', 'Loan'],
        'courier-settlement' => ['কুরিয়ার COD জমা', 'Courier COD settlement'], 'damage' => ['নষ্ট পণ্য', 'Damaged goods'], 'wastage' => ['নষ্ট কাঁচামাল', 'Ingredient wastage'],
    ];

    public function key(): string
    {
        return 'journal-entries';
    }

    public function title(): array
    {
        return ['bn' => 'জার্নাল এন্ট্রি', 'en' => 'Journal entries'];
    }

    public function description(): array
    {
        return ['bn' => 'প্রতিটি লেনদেন ডেবিট-ক্রেডিট আকারে — বিক্রি, ক্রয়, খরচ, পেমেন্ট সব', 'en' => 'Every transaction as debits and credits — sales, purchases, expenses, payments'];
    }

    public function note(): array
    {
        return $this->derivedNote('একদিনের কাউন্টার ও অনলাইন বিল একটি সারসংক্ষেপ ভাউচারে; বাকিতে বিক্রি আলাদা ভাউচারে (কাস্টমারসহ)।', 'A day\'s counter and online bills are one summary voucher; a bill left on credit has its own voucher with its customer.');
    }

    public function columns(): array
    {
        return [
            ['key' => 'date', 'bn' => 'তারিখ', 'en' => 'Date', 'type' => 'text'],
            ['key' => 'ref', 'bn' => 'ভাউচার', 'en' => 'Voucher', 'type' => 'text'],
            ['key' => 'desc', 'bn' => 'বিবরণ / অ্যাকাউন্ট', 'en' => 'Description / account', 'type' => 'text'],
            ['key' => 'debit', 'bn' => 'ডেবিট', 'en' => 'Debit', 'type' => 'money'],
            ['key' => 'credit', 'bn' => 'ক্রেডিট', 'en' => 'Credit', 'type' => 'money'],
            ['key' => 'party', 'bn' => 'পার্টি', 'en' => 'Party', 'type' => 'text'],
        ];
    }

    public function filters(array $shopIds): array
    {
        return [['key' => 'type', 'bn' => 'ধরন', 'en' => 'Type', 'options' => collect(self::TYPES)->map(fn ($t, $k) => ['value' => $k, 'bn' => $t[0], 'en' => $t[1]])->values()->all()]];
    }

    public function statement(array $shopIds, array $params, Request $request): array
    {
        [$from, $to] = $this->bounds($params);
        $book = Journal::build($shopIds, $from, $to);
        $display = Books::displayCodes($book['accounts']);
        $type = $params['filters']['type'] ?? null;

        $vouchers = array_values(array_filter($book['vouchers'], fn ($v) => $type === null || $v['type'] === $type));
        $total = count($vouchers);
        $rows = [];
        $dr = 0.0;
        $cr = 0.0;
        foreach (array_slice($vouchers, 0, self::CAP) as $v) {
            $rows[] = ['_kind' => 'head', 'date' => $v['date'], 'ref' => $v['ref'], 'desc' => $this->L($v['memo_bn'], $v['memo'])];
            foreach ($v['lines'] as $l) {
                $meta = $book['accounts'][$l['a']];
                $rows[] = [
                    '_indent' => 1, 'desc' => ['bn' => $display[$l['a']].' — '.$meta['bn'], 'en' => $display[$l['a']].' — '.$meta['en']],
                    'debit' => $l['dr'] ?: null, 'credit' => $l['cr'] ?: null, 'party' => $l['party']['name'] ?? null,
                ];
                $dr += $l['dr'];
                $cr += $l['cr'];
            }
        }
        if ($total > self::CAP) {
            $rows[] = ['_kind' => 'head', 'desc' => $this->L('⚠ প্রথম '.self::CAP.'টি ভাউচার দেখানো হলো ('.$total.'টির মধ্যে) — তারিখ ছোট করুন', '⚠ Showing the first '.self::CAP.' of '.$total.' vouchers — narrow the dates')];
        }
        $rows[] = ['_kind' => 'total', 'desc' => $this->L('মোট ('.min($total, self::CAP).'টি ভাউচার)', 'Total ('.min($total, self::CAP).' vouchers)'), 'debit' => round($dr, 2), 'credit' => round($cr, 2)];

        return ['rows' => $rows];
    }
}
