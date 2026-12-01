<?php

namespace App\Console\Commands;

use App\Models\Shop;
use Illuminate\Console\Command;

class ExpireSubscriptions extends Command
{
    protected $signature = 'zaylotix:expire-subscriptions';

    protected $description = 'No longer deactivates: reports shops past their subscription date (they stay active, owners get reminders).';

    /**
     * Only expires — never reactivates. Reactivation happens the moment an
     * admin records a subscription payment with a new expiry date (see
     * Admin\SubscriptionController::store), so this command can't undo a
     * manual suspension that isn't purely about an expired date.
     */
    public function handle(): int
    {
        // Owner's decision (2026-11-30): a passed subscription date no longer locks a shop. Only the admin's manual
        // status switch does. This command is kept (it is on the schedule) but only REPORTS; the daily reminder
        // (zaylotix:payment-reminders) tells overdue owners.
        $overdue = Shop::where('status', 'active')
            ->where('billing_follows_parent', false)
            ->whereNotNull('subscription_expiry')
            ->where('subscription_expiry', '<', now()->toDateString())
            ->count();

        $this->info("{$overdue} shop(s) are past their subscription date — left active, owners are reminded.");

        return self::SUCCESS;
    }
}
