<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountEntry;
use App\Models\Shop;
use App\Support\Activity;
use App\Support\PaymentAccounts;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * feature payment_accounts (owner only) — "which payment went into which account, in which branch".
 *
 * What it shows is what each account RECEIVED (sale tenders + customer due collections that name its method) plus the money the owner
 * added, took out, or moved by hand. Refunds and exchange pay-outs are NOT subtracted: shops keep exactly two real money buckets
 * (cash drawer, bank/wallet) and every pay-out goes against those, not against a named account. Rows with no account recorded (an older
 * sale, an exchange) fall to the branch's first account of that method, so nothing received goes missing from the totals.
 */
class PaymentAccountController extends Controller
{
    private const RANGES = ['today', 'week', 'month', 'year'];

    private function businessIds(): array
    {
        return Tenancy::businessShopIds();
    }

    private function range(Request $request): array
    {
        $preset = in_array($request->get('range'), self::RANGES, true) ? $request->get('range') : 'month';
        $to = now()->toDateString();
        $from = match ($preset) {
            'today' => $to,
            'week' => now()->subDays(6)->toDateString(),
            'year' => now()->startOfYear()->toDateString(),
            default => now()->startOfMonth()->toDateString(),
        };

        return [$preset, $from, $to];
    }

    /** @return array<int, array{shop_id:int, method:string, account:int|null, amount:float, count:int, source:string}> */
    private function receipts(array $shopIds, string $from, string $to): array
    {
        $sales = DB::table('sale_payments')
            ->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
            ->whereIn('sale_payments.shop_id', $shopIds)
            ->whereNull('sales.voided_at')->where('sales.counted_in_reports', true)
            ->whereBetween('sales.date', [$from, $to])
            ->whereIn('sale_payments.method', array_keys(PaymentAccount::METHODS))
            ->groupBy('sale_payments.shop_id', 'sale_payments.method', 'sale_payments.payment_account_id')
            ->selectRaw('sale_payments.shop_id, sale_payments.method, sale_payments.payment_account_id as account, SUM(sale_payments.amount) as amount, COUNT(*) as n')
            ->get()->map(fn ($r) => ['shop_id' => (int) $r->shop_id, 'method' => $r->method, 'account' => $r->account ? (int) $r->account : null, 'amount' => (float) $r->amount, 'count' => (int) $r->n, 'source' => 'sale']);

        $dues = DB::table('payments')
            ->whereIn('shop_id', $shopIds)
            ->whereBetween('date', [$from, $to])
            ->whereIn('method', array_keys(PaymentAccount::METHODS))
            ->groupBy('shop_id', 'method')
            ->selectRaw('shop_id, method, SUM(amount) as amount, COUNT(*) as n')
            ->get()->map(fn ($r) => ['shop_id' => (int) $r->shop_id, 'method' => $r->method, 'account' => null, 'amount' => (float) $r->amount, 'count' => (int) $r->n, 'source' => 'due']);

        return $sales->concat($dues)->all();
    }

    public function index(Request $request)
    {
        [$preset, $from, $to] = $this->range($request);
        $ids = $this->businessIds();

        $shops = Shop::withoutGlobalScopes()->whereIn('id', $ids)->where('is_head_office', false)->orderByRaw('parent_shop_id is not null')->orderBy('id')
            ->get(['id', 'name', 'name_en', 'is_warehouse', 'cash_balance', 'bank_balance']);
        $accounts = PaymentAccount::withoutGlobalScopes()->whereIn('shop_id', $ids)->orderBy('sort_order')->orderBy('id')->get();

        // a row with no recorded account belongs to the branch's first active account of that method
        $defaultFor = [];
        foreach ($accounts->where('is_active', true) as $a) {
            $defaultFor[$a->shop_id.':'.$a->method] ??= $a->id;
        }
        $received = [];
        $unassigned = [];
        foreach ($this->receipts($ids, $from, $to) as $r) {
            $accId = $r['account'] ?? ($defaultFor[$r['shop_id'].':'.$r['method']] ?? null);
            if (! $accId) {
                $unassigned[$r['shop_id']][$r['method']] = ($unassigned[$r['shop_id']][$r['method']] ?? 0) + $r['amount'];

                continue;
            }
            $received[$accId][$r['source']] = ($received[$accId][$r['source']] ?? 0) + $r['amount'];
            $received[$accId]['count'] = ($received[$accId]['count'] ?? 0) + $r['count'];
        }

        $entryRows = DB::table('payment_account_entries')->whereIn('shop_id', $ids)->whereBetween('date', [$from, $to])
            ->groupBy('payment_account_id', 'direction')->selectRaw('payment_account_id, direction, SUM(amount) as amount')->get();
        $manual = [];
        foreach ($entryRows as $e) {
            $manual[$e->payment_account_id][$e->direction] = (float) $e->amount;
        }

        $branches = $shops->map(function (Shop $s) use ($accounts, $received, $manual, $unassigned) {
            $rows = $accounts->where('shop_id', $s->id)->values()->map(function (PaymentAccount $a) use ($received, $manual) {
                $sale = round((float) ($received[$a->id]['sale'] ?? 0), 2);
                $due = round((float) ($received[$a->id]['due'] ?? 0), 2);
                $in = round((float) ($manual[$a->id]['in'] ?? 0), 2);
                $out = round((float) ($manual[$a->id]['out'] ?? 0), 2);

                return [
                    'id' => $a->id, 'method' => $a->method, 'name' => $a->name, 'number' => $a->number, 'is_active' => $a->is_active,
                    'sale' => $sale, 'due' => $due, 'count' => (int) ($received[$a->id]['count'] ?? 0), 'added' => $in, 'taken' => $out,
                    'net' => round($sale + $due + $in - $out, 2),
                ];
            });

            return [
                'id' => $s->id, 'name' => $s->name, 'is_warehouse' => (bool) $s->is_warehouse,
                'cash' => (float) $s->cash_balance, 'bank' => (float) $s->bank_balance,
                'accounts' => $rows,
                'received' => round($rows->sum(fn ($r) => $r['sale'] + $r['due']), 2),
                'unassigned' => collect($unassigned[$s->id] ?? [])->map(fn ($amt, $m) => ['method' => $m, 'amount' => round($amt, 2)])->values(),
            ];
        })->values();

        return Inertia::render('App/PaymentAccounts/Index', [
            'branchRows' => $branches,
            'range' => $preset,
            'from' => $from,
            'to' => $to,
            'methods' => PaymentAccount::METHODS,
            'activeShopId' => Tenancy::id(),
            'totalReceived' => round($branches->sum('received'), 2),
        ]);
    }

    public function show(Request $request, int $account)
    {
        [$preset, $from, $to] = $this->range($request);
        $ids = $this->businessIds();
        $acc = PaymentAccount::withoutGlobalScopes()->whereIn('shop_id', $ids)->findOrFail($account);
        $shop = Shop::withoutGlobalScopes()->find($acc->shop_id);

        $isDefault = PaymentAccounts::resolve($acc->shop_id, $acc->method) === $acc->id;
        $rows = [];

        $sales = DB::table('sale_payments')->join('sales', 'sales.id', '=', 'sale_payments.sale_id')->leftJoin('customers', 'customers.id', '=', 'sales.customer_id')
            ->where('sale_payments.shop_id', $acc->shop_id)->where('sale_payments.method', $acc->method)
            ->whereNull('sales.voided_at')->where('sales.counted_in_reports', true)->whereBetween('sales.date', [$from, $to])
            ->where(fn ($q) => $q->where('sale_payments.payment_account_id', $acc->id)->when($isDefault, fn ($q2) => $q2->orWhereNull('sale_payments.payment_account_id')))
            ->orderByDesc('sales.id')->limit(300)
            ->get(['sales.date', 'sales.invoice_no', 'sale_payments.amount', 'customers.name as customer']);
        foreach ($sales as $r) {
            $rows[] = ['date' => $r->date, 'label' => 'বিক্রি '.($r->invoice_no ?: ''), 'who' => $r->customer, 'amount' => (float) $r->amount, 'kind' => 'sale'];
        }
        if ($isDefault) {
            $dues = DB::table('payments')->leftJoin('customers', 'customers.id', '=', 'payments.customer_id')
                ->where('payments.shop_id', $acc->shop_id)->where('payments.method', $acc->method)->whereBetween('payments.date', [$from, $to])
                ->orderByDesc('payments.id')->limit(300)->get(['payments.date', 'payments.amount', 'customers.name as customer']);
            foreach ($dues as $r) {
                $rows[] = ['date' => $r->date, 'label' => 'বাকি আদায়', 'who' => $r->customer, 'amount' => (float) $r->amount, 'kind' => 'due'];
            }
        }
        $entries = PaymentAccountEntry::withoutGlobalScopes()->with('user:id,name')->where('payment_account_id', $acc->id)->whereBetween('date', [$from, $to])->orderByDesc('id')->limit(300)->get();
        foreach ($entries as $e) {
            $rows[] = [
                'date' => $e->date->toDateString(),
                'label' => $e->kind === 'transfer' ? ($e->direction === 'in' ? 'অন্য অ্যাকাউন্ট থেকে এসেছে' : 'অন্য অ্যাকাউন্টে গেছে') : ($e->direction === 'in' ? 'টাকা যোগ' : 'টাকা তোলা'),
                'who' => trim(($e->user?->name ?? '').' '.($e->note ? '· '.$e->note : '')),
                'amount' => $e->direction === 'in' ? (float) $e->amount : -(float) $e->amount,
                'kind' => $e->kind,
            ];
        }
        usort($rows, fn ($a, $b) => strcmp($b['date'], $a['date']));

        return Inertia::render('App/PaymentAccounts/Show', [
            'account' => ['id' => $acc->id, 'name' => $acc->name, 'number' => $acc->number, 'method' => $acc->method, 'is_active' => $acc->is_active],
            'branchName' => $shop?->name,
            'rows' => array_slice($rows, 0, 400),
            'total' => round(array_sum(array_column($rows, 'amount')), 2),
            'range' => $preset, 'from' => $from, 'to' => $to,
        ]);
    }

    public function storeAccount(Request $request)
    {
        $data = $request->validate([
            'shop_id' => ['required', 'integer'],
            'method' => ['required', Rule::in(array_keys(PaymentAccount::METHODS))],
            'name' => ['required', 'string', 'max:100'],
            'number' => ['nullable', 'string', 'max:60'],
        ]);
        abort_unless(in_array((int) $data['shop_id'], $this->businessIds(), true), 404);

        $a = PaymentAccount::withoutGlobalScopes()->create([
            'shop_id' => $data['shop_id'], 'method' => $data['method'], 'name' => $data['name'], 'number' => $data['number'] ?? null,
            'sort_order' => 10 + (int) PaymentAccount::withoutGlobalScopes()->where('shop_id', $data['shop_id'])->count(),
        ]);
        Activity::log('payment_account.create', "পেমেন্ট অ্যাকাউন্ট যোগ: {$a->name}", $a);

        return back()->with('success', 'অ্যাকাউন্ট যোগ হয়েছে।');
    }

    public function updateAccount(Request $request, int $account)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'number' => ['nullable', 'string', 'max:60'],
            'is_active' => ['required', 'boolean'],
        ]);
        $a = PaymentAccount::withoutGlobalScopes()->whereIn('shop_id', $this->businessIds())->findOrFail($account);
        $a->update($data);
        Activity::log('payment_account.update', "পেমেন্ট অ্যাকাউন্ট আপডেট: {$a->name}", $a);

        return back()->with('success', 'অ্যাকাউন্ট আপডেট হয়েছে।');
    }

    public function seedStandard(Request $request)
    {
        $data = $request->validate(['shop_id' => ['required', 'integer']]);
        abort_unless(in_array((int) $data['shop_id'], $this->businessIds(), true), 404);
        PaymentAccounts::seedStandard((int) $data['shop_id']);

        return back()->with('success', 'ক্যাশ, বিকাশ ও নগদ অ্যাকাউন্ট তৈরি হয়েছে।');
    }

    /** add money to / take money out of one account (the shop's cash or bank/wallet bucket moves with it) */
    public function entry(Request $request, int $account)
    {
        $data = $request->validate([
            'kind' => ['required', 'in:add,take'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999999'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $a = PaymentAccount::withoutGlobalScopes()->whereIn('shop_id', $this->businessIds())->findOrFail($account);
        $amount = round((float) $data['amount'], 2);
        $sign = $data['kind'] === 'add' ? 1 : -1;

        DB::transaction(function () use ($a, $data, $amount, $sign) {
            $shop = Shop::whereKey($a->shop_id)->lockForUpdate()->first();
            $col = $a->method === 'cash' ? 'cash_balance' : 'bank_balance';
            // like the cash ledger: allowed to go negative rather than silently clamping, so a real shortfall stays visible
            $shop->{$col} = (float) $shop->{$col} + $sign * $amount;
            $shop->save();

            $e = PaymentAccountEntry::withoutGlobalScopes()->create([
                'shop_id' => $a->shop_id, 'payment_account_id' => $a->id, 'direction' => $sign > 0 ? 'in' : 'out', 'kind' => $data['kind'],
                'amount' => $amount, 'note' => $data['note'] ?? null, 'user_id' => Auth::guard('web')->id(), 'date' => now()->toDateString(),
            ]);
            Activity::log('payment_account.'.$data['kind'], ($sign > 0 ? 'টাকা যোগ' : 'টাকা তোলা').': '.number_format($amount, 2)." — {$a->name}", $e);
        });

        return back()->with('success', $sign > 0 ? 'টাকা যোগ হয়েছে।' : 'টাকা তোলা হিসাবে লেখা হয়েছে।');
    }

    /** move money between two accounts of the same branch */
    public function transfer(Request $request)
    {
        $data = $request->validate([
            'from_id' => ['required', 'integer', 'different:to_id'],
            'to_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999999'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $ids = $this->businessIds();
        $from = PaymentAccount::withoutGlobalScopes()->whereIn('shop_id', $ids)->findOrFail($data['from_id']);
        $to = PaymentAccount::withoutGlobalScopes()->whereIn('shop_id', $ids)->findOrFail($data['to_id']);
        if ($from->shop_id !== $to->shop_id) {
            throw ValidationException::withMessages(['to_id' => 'দুটি অ্যাকাউন্ট একই শাখার হতে হবে।']);
        }
        $amount = round((float) $data['amount'], 2);

        DB::transaction(function () use ($from, $to, $amount, $data) {
            $shop = Shop::whereKey($from->shop_id)->lockForUpdate()->first();
            $bucket = fn (PaymentAccount $a) => $a->method === 'cash' ? 'cash_balance' : 'bank_balance';
            if ($bucket($from) !== $bucket($to)) { // cash <-> bank/wallet really moves between the two buckets
                $shop->{$bucket($from)} = (float) $shop->{$bucket($from)} - $amount;
                $shop->{$bucket($to)} = (float) $shop->{$bucket($to)} + $amount;
                $shop->save();
            }
            $by = Auth::guard('web')->id();
            foreach ([[$from, 'out'], [$to, 'in']] as [$acc, $dir]) {
                PaymentAccountEntry::withoutGlobalScopes()->create([
                    'shop_id' => $acc->shop_id, 'payment_account_id' => $acc->id, 'direction' => $dir, 'kind' => 'transfer',
                    'amount' => $amount, 'note' => $data['note'] ?? ($dir === 'out' ? "→ {$to->name}" : "← {$from->name}"), 'user_id' => $by, 'date' => now()->toDateString(),
                ]);
            }
            Activity::log('payment_account.transfer', "অ্যাকাউন্টে স্থানান্তর: {$from->name} → {$to->name} ".number_format($amount, 2), $from);
        });

        return back()->with('success', 'টাকা সরানো হয়েছে।');
    }
}
