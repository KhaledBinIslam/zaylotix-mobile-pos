<?php

namespace App\Support\Tables;

use App\Support\Ledger\Books;
use Illuminate\Http\Request;

/**
 * The books against the Reports page, line by line: the Reports' net profit, every reason the ledger's can legitimately differ, the
 * profit the books therefore expect — and the profit they actually show. What is left is "unexplained": it must be zero, and when it is
 * not, an owner (or a developer) is looking at a record that does not add up.
 */
class BooksCheckTable extends LedgerTable
{
    public function key(): string
    {
        return 'books-check';
    }

    public function title(): array
    {
        return ['bn' => 'বই বনাম রিপোর্ট — লাভের মিল', 'en' => 'Books vs Reports — the profit check'];
    }

    public function description(): array
    {
        return ['bn' => 'বইয়ের নিট লাভ আর রিপোর্ট পেজের নিট লাভ — কেন আলাদা হতে পারে তার প্রতিটি কারণসহ', 'en' => 'The books\' net profit against the Reports page\'s — with every reason they can differ'];
    }

    public function note(): array
    {
        return [
            'bn' => 'রিপোর্ট ও বইয়ের লাভ এক হওয়ার কথা, শুধু কয়েকটা জায়গায় হিসাবের নিয়ম আলাদা (ভ্যাট, স্টকহীন ক্রয়, কুরিয়ারের কম জমা)। সেগুলো নিচে আলাদা লাইনে — শেষে "ব্যাখ্যাহীন" ০ হতে হবে।',
            'en' => 'The Reports and the books should give the same profit; only a few rules differ (VAT, purchases that added no stock, courier shortages). Each is its own line below — "unexplained" at the end must be zero.',
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'line', 'bn' => 'বিবরণ', 'en' => 'Line', 'type' => 'text'],
            ['key' => 'amount', 'bn' => 'টাকা', 'en' => 'Amount', 'type' => 'money'],
        ];
    }

    public function statement(array $shopIds, array $params, Request $request): array
    {
        [$from, $to] = $this->bounds($params);
        $c = Books::check($shopIds, $from, $to);

        $rows = [['_kind' => 'sub', 'line' => $this->L('রিপোর্ট পেজের নিট লাভ', 'Net profit on the Reports page'), 'amount' => $c['reports_net']]];
        foreach ($c['items'] as $i) {
            $rows[] = ['_indent' => 1, 'line' => $this->L($i['bn'], $i['en']), 'amount' => round($i['amount'], 2)];
        }
        $rows[] = ['_kind' => 'sub', 'line' => $this->L('বইয়ের যা হওয়ার কথা', 'What the books should show'), 'amount' => $c['expected']];
        $rows[] = ['_kind' => 'sub', 'line' => $this->L('বইয়ের নিট লাভ (আয় − খরচ)', 'Net profit in the books (income − costs)'), 'amount' => $c['ledger_net']];
        $rows[] = ['_kind' => 'total', 'line' => $this->L('ব্যাখ্যাহীন পার্থক্য (০ হতে হবে)', 'Unexplained difference (must be 0)'), 'amount' => $c['unexplained']];
        if (abs($c['unexplained']) > 0.005) {
            $rows[] = ['_kind' => 'head', 'line' => $this->L(
                'কিছু বিলের সংরক্ষিত লাভ (profit) তার লাইনের (দাম − খরচ) হিসাবের সাথে মেলে না — পুরনো বা বদলানো রেকর্ড হতে পারে। রিপোর্ট সংরক্ষিত লাভ ধরে, বই লাইন থেকে হিসাব করে।',
                'For some bills the saved profit does not match what their lines say (price − cost) — an older or edited record. The Reports use the saved profit; the books work it out from the lines.'
            )];
        }
        $rows[] = ['_kind' => 'head', 'line' => $this->L('ভাউচার: '.$c['trial']['vouchers'].'টি, না-মেলা: '.$c['trial']['unbalanced'].'টি', 'Vouchers: '.$c['trial']['vouchers'].', not balanced: '.$c['trial']['unbalanced'])];

        return ['rows' => $rows];
    }
}
