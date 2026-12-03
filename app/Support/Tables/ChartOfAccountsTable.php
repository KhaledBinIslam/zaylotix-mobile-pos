<?php

namespace App\Support\Tables;

use App\Support\Ledger\Anchors;
use App\Support\Ledger\Books;
use App\Support\Ledger\Chart;
use Illuminate\Http\Request;

/**
 * The chart of accounts of the derived double-entry books: every account (fixed ones, plus one per expense category), its type, its
 * normal side and — for the accounts the app keeps a balance for — what stands in it today. Also lists, plainly, what the books do not read yet.
 */
class ChartOfAccountsTable extends LedgerTable
{
    private const TYPES = [
        'asset' => ['সম্পদ (যা আছে)', 'Assets'], 'liability' => ['দায় (যা দেনা আছে)', 'Liabilities'], 'equity' => ['মালিকানা', 'Equity'],
        'income' => ['আয়', 'Income'], 'expense' => ['খরচ', 'Expenses'],
    ];

    public function key(): string
    {
        return 'chart-of-accounts';
    }

    public function title(): array
    {
        return ['bn' => 'হিসাবের তালিকা (Chart of Accounts)', 'en' => 'Chart of accounts'];
    }

    public function description(): array
    {
        return ['bn' => 'সব অ্যাকাউন্ট — সম্পদ, দায়, মালিকানা, আয়, খরচ — ও আজ কোনটায় কত আছে', 'en' => 'Every account — assets, liabilities, equity, income, expenses — and what stands in each today'];
    }

    public function note(): array
    {
        return $this->derivedNote('আজকের ব্যালান্স শুধু সেই অ্যাকাউন্টগুলোর, যেগুলোর হিসাব অ্যাপ নিজেই রাখে (ক্যাশ, ব্যাংক, বাকি, দেনা, স্টক …)।', 'The balance shown is for the accounts whose figure the app keeps itself (cash, bank, dues, payables, stock …).');
    }

    public function showsDateFilter(): bool
    {
        return false;
    }

    public function columns(): array
    {
        return [
            ['key' => 'code', 'bn' => 'কোড', 'en' => 'Code', 'type' => 'text'],
            ['key' => 'name', 'bn' => 'অ্যাকাউন্ট', 'en' => 'Account', 'type' => 'text'],
            ['key' => 'side', 'bn' => 'স্বাভাবিক দিক', 'en' => 'Normal side', 'type' => 'text'],
            ['key' => 'balance', 'bn' => 'আজকের ব্যালান্স', 'en' => 'Balance today', 'type' => 'money'],
        ];
    }

    public function statement(array $shopIds, array $params, Request $request): array
    {
        $accounts = $this->accountList($shopIds);
        $display = Books::displayCodes($accounts);
        $anchors = Anchors::today($shopIds);
        $anchored = Chart::anchored();

        $rows = [];
        foreach (self::TYPES as $type => [$bn, $en]) {
            $rows[] = ['_kind' => 'head', 'code' => '', 'name' => $this->L($bn, $en)];
            $codes = array_map('strval', array_keys(array_filter($accounts, fn ($m) => $m['type'] === $type))); // PHP makes '1010' an int key: back to strings
            usort($codes, fn ($a, $b) => (string) $display[$a] <=> (string) $display[$b]);
            foreach ($codes as $code) {
                $meta = $accounts[$code];
                $rows[] = [
                    '_indent' => 1, 'code' => $display[$code], 'name' => $this->accountName($meta),
                    'side' => Chart::debitNormal($meta) ? $this->L('ডেবিট', 'Debit') : $this->L('ক্রেডিট', 'Credit'),
                    'balance' => in_array($code, $anchored, true) ? round((float) ($anchors[$code] ?? 0.0), 2) : null,
                ];
            }
        }
        $rows[] = ['_kind' => 'head', 'code' => '', 'name' => $this->L('এখনও এই বইয়ে নেই', 'Not in these books yet')];
        foreach (Books::notCovered() as $n) {
            $rows[] = ['_indent' => 1, 'code' => '', 'name' => $this->L($n['bn'], $n['en'])];
        }

        return ['rows' => $rows];
    }
}
