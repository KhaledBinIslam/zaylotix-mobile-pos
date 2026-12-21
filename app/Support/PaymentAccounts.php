<?php

namespace App\Support;

use App\Models\PaymentAccount;

/** feature payment_accounts — which account a payment lands in. Pure lookup helpers; nothing here moves money. */
class PaymentAccounts
{
    /**
     * The account a tender line goes to: the one the cashier picked (when it is really this branch's, active and of this method),
     * otherwise the branch's first active account of that method. null = the branch has no account for it (it is simply not tracked).
     */
    public static function resolve(int $shopId, string $method, ?int $requestedId = null): ?int
    {
        $base = PaymentAccount::withoutGlobalScopes()->where('shop_id', $shopId)->where('method', $method)->where('is_active', true);
        if ($requestedId) {
            $hit = (clone $base)->whereKey($requestedId)->value('id');
            if ($hit) {
                return (int) $hit;
            }
        }

        return ($id = $base->orderBy('sort_order')->orderBy('id')->value('id')) ? (int) $id : null;
    }

    /** the three accounts a new branch starts with */
    public static function seedStandard(int $shopId): void
    {
        if (PaymentAccount::withoutGlobalScopes()->where('shop_id', $shopId)->exists()) {
            return;
        }
        foreach ([['cash', 'ক্যাশ ড্রয়ার'], ['bkash', 'বিকাশ'], ['nagad', 'নগদ']] as $i => [$method, $name]) {
            PaymentAccount::withoutGlobalScopes()->create(['shop_id' => $shopId, 'method' => $method, 'name' => $name, 'sort_order' => $i]);
        }
    }
}
