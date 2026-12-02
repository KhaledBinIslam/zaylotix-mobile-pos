<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/** Sent to the cashier / waiters (everyone with the POS permission) the moment the kitchen has finished the LAST dish of a table order. */
class KitchenOrderReady extends Notification
{
    public function __construct(private readonly int $orderId, private readonly string $table, private readonly int $dishes)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => 'kitchen_order_ready',
            'title' => '🍽 অর্ডার তৈরি',
            'message' => "{$this->table}-এর অর্ডার তৈরি — {$this->dishes}টি আইটেম পরিবেশনের জন্য প্রস্তুত।",
            'order_id' => $this->orderId,
        ];
    }
}
