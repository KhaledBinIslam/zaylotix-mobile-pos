<?php

namespace App\Support\Tables;

use App\Support\Ledger\Books;
use App\Support\Ledger\Chart;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** A customer's or a supplier's statement: what they owed at the start, every bill / payment / return in the period and what stands now. */
abstract class PartyLedgerTable extends GeneralLedgerTable
{
    /** 'c' customer | 's' supplier */
    abstract protected function partyType(): string;

    /** @return array<int,array{id:int,name:string}> */
    abstract protected function parties(array $shopIds): array;

    public function columns(): array
    {
        return [
            ['key' => 'date', 'bn' => 'তারিখ', 'en' => 'Date', 'type' => 'text'],
            ['key' => 'ref', 'bn' => 'ভাউচার', 'en' => 'Voucher', 'type' => 'text'],
            ['key' => 'memo', 'bn' => 'বিবরণ', 'en' => 'Description', 'type' => 'text'],
            ['key' => 'debit', 'bn' => 'ডেবিট', 'en' => 'Debit', 'type' => 'money'],
            ['key' => 'credit', 'bn' => 'ক্রেডিট', 'en' => 'Credit', 'type' => 'money'],
            ['key' => 'balance', 'bn' => 'ব্যালান্স', 'en' => 'Balance', 'type' => 'money'],
        ];
    }

    public function filters(array $shopIds): array
    {
        $parties = $this->parties($shopIds);

        return [[
            'key' => 'party', 'bn' => $this->partyType() === 'c' ? 'কাস্টমার' : 'সাপ্লায়ার', 'en' => $this->partyType() === 'c' ? 'Customer' : 'Supplier', 'noAll' => true,
            'default' => $parties ? $this->partyType().':'.$parties[0]['id'] : null,
            'options' => array_map(fn ($p) => ['value' => $this->partyType().':'.$p['id'], 'bn' => $p['name'], 'en' => $p['name']], $parties),
        ]];
    }

    public function statement(array $shopIds, array $params, Request $request): array
    {
        [$from, $to] = $this->bounds($params);
        $party = $params['filters']['party'] ?? null;
        if (! $party) {
            return ['rows' => [['_kind' => 'head', 'memo' => $this->L('বেছে নেওয়ার মতো কেউ নেই', 'There is nobody to choose yet')]]];
        }
        $l = Books::ledger($shopIds, $from, $to, $this->partyType() === 'c' ? Chart::AR : Chart::AP, $party);

        return ['rows' => $this->ledgerRows($l)];
    }

    /** the parties that owe or are owed, or moved in the last year — most recent first, capped */
    protected function activeIds(string $table, string $balanceColumn, array $shopIds, string $partyColumn, array $sources): array
    {
        $ids = DB::table($table)->whereIn('shop_id', $shopIds)->whereNull('deleted_at')->where($balanceColumn, '!=', 0)->pluck('id')->all();
        foreach ($sources as [$sourceTable, $column]) {
            $ids = array_merge($ids, DB::table($sourceTable)->whereIn('shop_id', $shopIds)->whereNotNull($column)->where('date', '>=', now()->subYear()->toDateString())->distinct()->pluck($column)->all());
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }
}
