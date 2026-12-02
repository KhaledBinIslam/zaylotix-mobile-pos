<?php

namespace App\Support\Tables;

use App\Models\CashTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The cash & bank ledger of MANUAL entries — money the owner put in, took out, or moved between the cash drawer and the bank.
 * (Sales, expenses and payments move cash and bank too, but they live in their own tables: the sales table, the expense list and the
 * supplier payments; this one is the part that has no other home.)
 */
class CashLedgerTable extends TableDefinition
{
    private const TYPES = [
        'deposit' => ['জমা (টাকা ঢোকানো)', 'Deposit (money put in)', 'green'],
        'withdraw' => ['উত্তোলন (টাকা বের করা)', 'Withdrawal (money taken out)', 'red'],
        'cash_to_bank' => ['ক্যাশ → ব্যাংক', 'Cash → bank', 'blue'],
        'bank_to_cash' => ['ব্যাংক → ক্যাশ', 'Bank → cash', 'blue'],
        'bank_to_bank' => ['ব্যাংক → ব্যাংক', 'Bank → bank', 'gray'],
    ];

    public function key(): string
    {
        return 'cash-ledger';
    }

    public function title(): array
    {
        return ['bn' => 'ক্যাশ ও ব্যাংক লেজার (হাতে লেখা এন্ট্রি)', 'en' => 'Cash & bank ledger (manual entries)'];
    }

    public function description(): array
    {
        return ['bn' => 'মালিকের জমা, উত্তোলন ও ক্যাশ-ব্যাংকের মধ্যে টাকা সরানো', 'en' => 'Money the owner put in, took out, or moved between cash and bank'];
    }

    public function note(): array
    {
        return [
            'bn' => 'বিক্রি, খরচ ও পেমেন্টেও ক্যাশ-ব্যাংক বদলায় — সেগুলো নিজ নিজ টেবিলে (বিক্রির তালিকা, খরচের তালিকা, সাপ্লায়ারকে পরিশোধ) আছে। এখানে শুধু হাতে লেখা এন্ট্রি।',
            'en' => 'Sales, expenses and payments move cash and bank too — they are in their own tables (sales, expenses, supplier payments). This table is the manual entries only.',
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

    public function columns(): array
    {
        return [
            ['key' => 'date', 'bn' => 'তারিখ', 'en' => 'Date', 'type' => 'date', 'sort' => 'cash_transactions.date'],
            ['key' => 'ref', 'bn' => 'আইডি', 'en' => 'ID', 'type' => 'text', 'sort' => 'cash_transactions.id'],
            ['key' => 'type', 'bn' => 'ধরন', 'en' => 'Type', 'type' => 'badge', 'sort' => 'cash_transactions.type'],
            ['key' => 'amount', 'bn' => 'পরিমাণ', 'en' => 'Amount', 'type' => 'money', 'sort' => 'cash_transactions.amount'],
            ['key' => 'from', 'bn' => 'কোথা থেকে', 'en' => 'From', 'type' => 'text'],
            ['key' => 'to', 'bn' => 'কোথায়', 'en' => 'To', 'type' => 'text'],
            ['key' => 'note', 'bn' => 'নোট', 'en' => 'Note', 'type' => 'text'],
            ['key' => 'user', 'bn' => 'কে লিখেছে', 'en' => 'Entered by', 'type' => 'text', 'hidden' => true],
            ['key' => 'branch', 'bn' => 'শাখা', 'en' => 'Branch', 'type' => 'text', 'hidden' => true],
        ];
    }

    public function query(array $shopIds, Request $request): Builder
    {
        return CashTransaction::withoutGlobalScopes()->whereIn('cash_transactions.shop_id', $shopIds)
            ->leftJoin('users', 'users.id', '=', 'cash_transactions.user_id')
            ->leftJoin('shops', 'shops.id', '=', 'cash_transactions.shop_id')
            ->select('cash_transactions.*', 'users.name as user_name', 'shops.name as branch_name');
    }

    public function searchable(): array
    {
        return ['cash_transactions.note', 'cash_transactions.from_label', 'cash_transactions.to_label'];
    }

    public function dateColumn(): ?string
    {
        return 'cash_transactions.date';
    }

    public function defaultDays(): ?int
    {
        return 90;
    }

    public function filters(array $shopIds): array
    {
        return [['key' => 'type', 'bn' => 'ধরন', 'en' => 'Type', 'options' => collect(self::TYPES)->map(fn ($t, $k) => ['value' => $k, 'bn' => $t[0], 'en' => $t[1]])->values()->all()]];
    }

    public function applyFilter(Builder $q, string $key, string $value, Request $request): void
    {
        if ($key === 'type') {
            $q->where('cash_transactions.type', $value);
        }
    }

    public function rows(Collection $records, array $shopIds): array
    {
        return $records->map(function ($t) {
            [$bn, , $badge] = self::TYPES[$t->type] ?? [$t->type, $t->type, 'gray'];

            return [
                '_id' => $t->id, 'date' => substr((string) $t->date, 0, 10), 'ref' => 'CT-'.$t->id, 'type' => ['v' => $bn, 'badge' => $badge], 'amount' => (float) $t->amount,
                'from' => $t->from_label ?: '—', 'to' => $t->to_label ?: '—', 'note' => $t->note ?: '—', 'user' => $t->user_name, 'branch' => $t->branch_name,
            ];
        })->all();
    }

    public function summary(Builder $filtered): array
    {
        $t = $this->aggregate($filtered, ['count(*) as n', 'coalesce(sum(cash_transactions.amount), 0) as total']);

        return ['date' => (int) $t->n.' টি', 'amount' => round((float) $t->total, 2)];
    }
}
