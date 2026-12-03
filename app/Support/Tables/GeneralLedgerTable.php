<?php

namespace App\Support\Tables;

use App\Support\Ledger\Books;
use App\Support\Ledger\Chart;
use Illuminate\Http\Request;

/**
 * The general ledger of ONE account (chosen from the list): its opening balance, every line that touched it in the period with the
 * running balance, and its closing balance.
 */
class GeneralLedgerTable extends LedgerTable
{
    public function key(): string
    {
        return 'general-ledger';
    }

    public function title(): array
    {
        return ['bn' => 'জেনারেল লেজার (খতিয়ান)', 'en' => 'General ledger'];
    }

    public function description(): array
    {
        return ['bn' => 'একটি অ্যাকাউন্ট বেছে নিন — শুরুর ব্যালান্স, প্রতিটি লেনদেন ও চলতি ব্যালান্স', 'en' => 'Pick an account — its opening balance, every transaction and the running balance'];
    }

    public function note(): array
    {
        return $this->derivedNote('উপরে অ্যাকাউন্ট বেছে নিন।', 'Pick the account above.');
    }

    public function columns(): array
    {
        return [
            ['key' => 'date', 'bn' => 'তারিখ', 'en' => 'Date', 'type' => 'text'],
            ['key' => 'ref', 'bn' => 'ভাউচার', 'en' => 'Voucher', 'type' => 'text'],
            ['key' => 'memo', 'bn' => 'বিবরণ', 'en' => 'Description', 'type' => 'text'],
            ['key' => 'party', 'bn' => 'পার্টি', 'en' => 'Party', 'type' => 'text'],
            ['key' => 'debit', 'bn' => 'ডেবিট', 'en' => 'Debit', 'type' => 'money'],
            ['key' => 'credit', 'bn' => 'ক্রেডিট', 'en' => 'Credit', 'type' => 'money'],
            ['key' => 'balance', 'bn' => 'ব্যালান্স', 'en' => 'Balance', 'type' => 'money'],
        ];
    }

    public function filters(array $shopIds): array
    {
        $accounts = $this->accountList($shopIds);
        $display = Books::displayCodes($accounts);
        $codes = array_map('strval', array_keys($accounts));
        usort($codes, fn ($a, $b) => (string) $display[$a] <=> (string) $display[$b]);

        return [[
            'key' => 'account', 'bn' => 'অ্যাকাউন্ট', 'en' => 'Account', 'noAll' => true, 'default' => Chart::CASH,
            'options' => array_map(fn ($c) => ['value' => $c, 'bn' => $display[$c].' — '.$accounts[$c]['bn'], 'en' => $display[$c].' — '.$accounts[$c]['en']], $codes),
        ]];
    }

    /** the account the picker chose (cash when nothing was); a hook so the cash book can narrow it */
    protected function account(array $params): string
    {
        return $params['filters']['account'] ?? Chart::CASH;
    }

    public function statement(array $shopIds, array $params, Request $request): array
    {
        [$from, $to] = $this->bounds($params);
        $code = $this->account($params);
        $l = Books::ledger($shopIds, $from, $to, $code);

        return ['rows' => $this->ledgerRows($l)];
    }

    /** @param  array<string,mixed>  $l  a Books::ledger() result */
    protected function ledgerRows(array $l): array
    {
        $rows = [['_kind' => 'sub', 'memo' => $this->L('শুরুর ব্যালান্স', 'Opening balance'), 'balance' => $l['opening']]];
        foreach ($l['rows'] as $r) {
            $rows[] = ['date' => $r['date'], 'ref' => $r['ref'], 'memo' => $this->L($r['memo_bn'], $r['memo']), 'party' => $r['party'], 'debit' => $r['dr'] ?: null, 'credit' => $r['cr'] ?: null, 'balance' => $r['balance']];
        }
        $rows[] = ['_kind' => 'total', 'memo' => $this->L('মোট ও শেষের ব্যালান্স', 'Totals and closing balance'), 'debit' => $l['dr'], 'credit' => $l['cr'], 'balance' => $l['closing']];
        if (! $l['anchored']) {
            $rows[] = ['_kind' => 'head', 'memo' => $this->L('এই অ্যাকাউন্টের কোনো রেকর্ড-করা ব্যালান্স নেই, তাই শুরু শূন্য থেকে ধরা', 'This account has no recorded balance, so it starts from zero')];
        }

        return $rows;
    }
}
