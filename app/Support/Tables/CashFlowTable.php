<?php

namespace App\Support\Tables;

use App\Support\Ledger\Books;
use Illuminate\Http\Request;

/** Cash flow of the period: what came into and went out of the cash drawer and the bank, by what it was for, with the opening and closing balance. */
class CashFlowTable extends LedgerTable
{
    public function key(): string
    {
        return 'cash-flow';
    }

    public function title(): array
    {
        return ['bn' => 'ক্যাশ ফ্লো', 'en' => 'Cash flow'];
    }

    public function description(): array
    {
        return ['bn' => 'এই সময়ে ক্যাশ ও ব্যাংকে কীভাবে টাকা এলো ও গেলো — কাজের হিসাব ও মালিকের লেনদেন আলাদা', 'en' => 'How money moved through the cash drawer and the bank — operations and the owner\'s side apart'];
    }

    public function note(): array
    {
        return $this->derivedNote('ক্যাশ থেকে ব্যাংকে (বা উল্টো) সরানো টাকা মোটে কিছু বদলায় না — আলাদা লাইনে দেখানো।', 'Money moved between cash and bank changes the total by nothing — shown on its own line.');
    }

    public function columns(): array
    {
        return [
            ['key' => 'line', 'bn' => 'বিবরণ', 'en' => 'Line', 'type' => 'text'],
            ['key' => 'cash', 'bn' => 'ক্যাশ', 'en' => 'Cash', 'type' => 'money'],
            ['key' => 'bank', 'bn' => 'ব্যাংক / মোবাইল', 'en' => 'Bank / mobile', 'type' => 'money'],
            ['key' => 'total', 'bn' => 'মোট', 'en' => 'Total', 'type' => 'money'],
        ];
    }

    public function statement(array $shopIds, array $params, Request $request): array
    {
        [$from, $to] = $this->bounds($params);
        $f = Books::cashFlow($shopIds, $from, $to);

        $row = fn (array $label, float $cash, float $bank, array $extra = []) => ['line' => $label, 'cash' => round($cash, 2), 'bank' => round($bank, 2), 'total' => round($cash + $bank, 2)] + $extra;
        $rows = [['_kind' => 'sub', 'line' => $this->L('শুরুর ব্যালান্স', 'Opening balance'), 'cash' => $f['opening']['cash'], 'bank' => $f['opening']['bank'], 'total' => round($f['opening']['cash'] + $f['opening']['bank'], 2)]];

        foreach (['operating' => ['কাজ থেকে (বিক্রি, ক্রয়, খরচ)', 'Operations (sales, purchases, expenses)'], 'financing' => ['মালিক, পার্টনার ও ধার', 'Owner, partners and loans']] as $section => [$bn, $en]) {
            $rows[] = ['_kind' => 'head', 'line' => $this->L($bn, $en)];
            $sc = 0.0;
            $sb = 0.0;
            foreach ($f['groups'] as $g) {
                if ($g['section'] !== $section) {
                    continue;
                }
                $rows[] = $row($this->L($g['bn'], $g['en']), $g['cash'], $g['bank'], ['_indent' => 1]);
                $sc += $g['cash'];
                $sb += $g['bank'];
            }
            $rows[] = $row($this->L($section === 'operating' ? 'কাজ থেকে নিট' : 'মালিক/ধার থেকে নিট', $section === 'operating' ? 'Net from operations' : 'Net from owner, partners and loans'), $sc, $sb, ['_kind' => 'sub']);
        }
        if ($f['transfer']['cash'] != 0.0 || $f['transfer']['bank'] != 0.0) {
            $rows[] = $row($this->L('ক্যাশ ↔ ব্যাংক সরানো (মোটে ০)', 'Moved between cash and bank (net zero)'), $f['transfer']['cash'], $f['transfer']['bank']);
        }
        $rows[] = $row($this->L('এই সময়ে নিট পরিবর্তন', 'Net change in the period'), $f['net']['cash'], $f['net']['bank'], ['_kind' => 'sub']);
        $rows[] = $row($this->L('শেষের ব্যালান্স', 'Closing balance'), $f['closing']['cash'], $f['closing']['bank'], ['_kind' => 'total']);

        return ['rows' => $rows];
    }
}
