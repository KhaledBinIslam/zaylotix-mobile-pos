<?php

namespace App\Support\Tables;

use App\Support\Ledger\Books;
use App\Support\Ledger\Chart;
use Illuminate\Http\Request;

/**
 * Trial balance of the period: for every account the opening balance, the debits and credits of the period and the closing balance,
 * in debit and credit columns. The columns add up (total debits = total credits) because every voucher balances and ONE labelled line —
 * opening balance equity, the balancing figure — holds everything from before the period.
 */
class TrialBalanceTable extends LedgerTable
{
    public function key(): string
    {
        return 'trial-balance';
    }

    public function title(): array
    {
        return ['bn' => 'ট্রায়াল ব্যালান্স', 'en' => 'Trial balance'];
    }

    public function description(): array
    {
        return ['bn' => 'প্রতিটি অ্যাকাউন্টের শুরুর ব্যালান্স, এই সময়ের ডেবিট-ক্রেডিট ও শেষের ব্যালান্স — মোট ডেবিট = মোট ক্রেডিট', 'en' => 'Opening balance, the period\'s debits and credits and the closing balance of every account — total debits = total credits'];
    }

    public function note(): array
    {
        return $this->derivedNote('"শুরুর/মিলানো ইকুইটি" লাইনটাই বালান্সিং ফিগার — এই সময়ের আগের সবকিছু ও যা অ্যাপে নড়াচড়া হিসেবে লেখা হয়নি তা এখানে।', 'The "opening balance equity" line is the balancing figure — it holds everything from before the period and anything the app never recorded as a movement.');
    }

    public function columns(): array
    {
        return [
            ['key' => 'code', 'bn' => 'কোড', 'en' => 'Code', 'type' => 'text'],
            ['key' => 'name', 'bn' => 'অ্যাকাউন্ট', 'en' => 'Account', 'type' => 'text'],
            ['key' => 'open_dr', 'bn' => 'শুরু — ডেবিট', 'en' => 'Opening Dr', 'type' => 'money'],
            ['key' => 'open_cr', 'bn' => 'শুরু — ক্রেডিট', 'en' => 'Opening Cr', 'type' => 'money'],
            ['key' => 'dr', 'bn' => 'এই সময়ে ডেবিট', 'en' => 'Period Dr', 'type' => 'money'],
            ['key' => 'cr', 'bn' => 'এই সময়ে ক্রেডিট', 'en' => 'Period Cr', 'type' => 'money'],
            ['key' => 'close_dr', 'bn' => 'শেষ — ডেবিট', 'en' => 'Closing Dr', 'type' => 'money'],
            ['key' => 'close_cr', 'bn' => 'শেষ — ক্রেডিট', 'en' => 'Closing Cr', 'type' => 'money'],
        ];
    }

    public function statement(array $shopIds, array $params, Request $request): array
    {
        [$from, $to] = $this->bounds($params);
        $t = Books::trial($shopIds, $from, $to);
        $display = Books::displayCodes(collect($t['rows'])->mapWithKeys(fn ($r) => [$r['code'] => $r['meta']])->all());

        $rows = [];
        $sum = ['open_dr' => 0.0, 'open_cr' => 0.0, 'dr' => 0.0, 'cr' => 0.0, 'close_dr' => 0.0, 'close_cr' => 0.0];
        foreach ($t['rows'] as $r) {
            if ($r['opening'] == 0.0 && $r['dr'] == 0.0 && $r['cr'] == 0.0 && $r['closing'] == 0.0) {
                continue;
            }
            [$od, $oc] = $this->drCr($r['meta'], $r['opening']);
            [$cd, $cc] = $this->drCr($r['meta'], $r['closing']);
            $row = ['code' => $display[$r['code']], 'name' => $this->accountName($r['meta']), 'open_dr' => $od, 'open_cr' => $oc, 'dr' => $r['dr'], 'cr' => $r['cr'], 'close_dr' => $cd, 'close_cr' => $cc];
            if ($r['code'] === Chart::OPENING_EQ) {
                $row['_kind'] = 'sub';
            }
            foreach ($sum as $k => $_) {
                $sum[$k] += $row[$k];
            }
            $rows[] = $row;
        }
        $rows[] = ['_kind' => 'total', 'code' => '', 'name' => $this->L('মোট', 'Total')] + array_map(fn ($v) => round($v, 2), $sum);
        if ($t['unbalanced'] > 0) {
            $rows[] = ['_kind' => 'head', 'code' => '', 'name' => $this->L('⚠ '.$t['unbalanced'].'টি ভাউচার মেলেনি — অ্যাপের রেকর্ডে অসঙ্গতি', '⚠ '.$t['unbalanced'].' voucher(s) do not balance — an inconsistency in the records')];
        }

        return ['rows' => $rows];
    }
}
