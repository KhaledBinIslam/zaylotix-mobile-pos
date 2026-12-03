<?php

namespace App\Support\Tables;

use App\Support\Ledger\Books;
use App\Support\Ledger\Chart;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Shared by the tables of the derived double-entry books (chart of accounts, journal, general ledger, trial balance, cash book, cash flow,
 * the check against the Reports, customer and supplier ledgers): one permission, one feature, one date range, one honest note.
 */
abstract class LedgerTable extends StatementTable
{
    public function group(): string
    {
        return 'books';
    }

    public function permission(): ?string
    {
        return 'accounts';
    }

    public function feature(): ?string
    {
        return 'accounting_ledger';
    }

    public function showsDateFilter(): bool
    {
        return true;
    }

    /** nothing chosen = this month so far; never more than two years back from the end date (every voucher of the range is built for the page) */
    public function range(Request $request): array
    {
        $to = (string) ($request->query('to') ?: now()->toDateString());
        $from = (string) ($request->query('from') ?: now()->startOfMonth()->toDateString());
        try {
            $floor = Carbon::parse($to)->subDays(731)->toDateString();
        } catch (\Throwable) {
            return [now()->startOfMonth()->toDateString(), now()->toDateString()];
        }

        return [max($from, $floor), $to];
    }

    public function how(): ?array
    {
        return [
            'bn' => 'তারিখ বেছে নিন — হিসাব সাথে সাথে বদলে যাবে। এই বইগুলো অ্যাপের নিজের রেকর্ড (বিল, পেমেন্ট, ক্রয়, খরচ …) থেকে বানানো, তাই রেকর্ড ঠিক করলে বইও ঠিক হয়ে যায়। "বই বনাম রিপোর্ট" খুললে দেখবেন লাভ কোথায় আলাদা ও কেন। Excel/CSV নিন বা প্রিন্ট করুন।',
            'en' => 'Pick the dates — it updates at once. These books are made from the records the app keeps (bills, payments, purchases, expenses …), so correcting a record corrects the books. Open "Books vs Reports" to see where and why the profit differs. Download Excel/CSV or print.',
        ];
    }

    protected function L(string $bn, string $en): array
    {
        return ['bn' => $bn, 'en' => $en];
    }

    /** the derived-books note every ledger table starts with */
    protected function derivedNote(string $bn, string $en): array
    {
        return [
            'bn' => $bn.' এই বই অ্যাপের নিজের রেকর্ড (বিল, পেমেন্ট, ক্রয়, খরচ …) থেকে বানানো — আলাদা করে সংরক্ষিত নয়, তাই কখনো রেকর্ডের সাথে অমিল হয় না। যেদিনের ব্যালান্স জানা নেই, তা আজকের রেকর্ড করা ব্যালান্স থেকে পরের নড়াচড়া বাদ দিয়ে বের করা।',
            'en' => $en.' These books are derived from the app\'s own records (bills, payments, purchases, expenses …) — nothing is stored separately, so they cannot drift from the records. A past day\'s balance is today\'s recorded balance with the movements since taken back out.',
        ];
    }

    /**
     * Every account the chosen shops can have: the fixed ones and one per expense category name — enough for a picker, without
     * building the journal.
     *
     * @return array<string,array{bn:string,en:string,type:string}>
     */
    protected function accountList(array $shopIds): array
    {
        $accounts = Chart::fixed();
        foreach (DB::table('expense_categories')->whereIn('shop_id', $shopIds)->orderBy('name')->get(['name', 'name_en']) as $c) {
            $key = Chart::expenseKey($c->name);
            $accounts[$key] ??= ['bn' => $c->name, 'en' => $c->name_en ?: $c->name, 'type' => 'expense'];
        }

        return $accounts;
    }

    protected function accountName(array $meta): array
    {
        return ['bn' => $meta['bn'], 'en' => $meta['en']];
    }

    /** a natural-side balance as a [debit, credit] pair for its account */
    protected function drCr(array $meta, float $natural): array
    {
        $debitNormal = Chart::debitNormal($meta);
        if ($natural == 0.0) {
            return [0.0, 0.0];
        }
        $isDebit = $debitNormal ? $natural > 0 : $natural < 0;

        return $isDebit ? [round(abs($natural), 2), 0.0] : [0.0, round(abs($natural), 2)];
    }

    protected function shown(array $codes, array $accounts): array
    {
        $display = Books::displayCodes($accounts);

        return array_map(fn ($c) => $display[$c] ?? $c, $codes);
    }
}
