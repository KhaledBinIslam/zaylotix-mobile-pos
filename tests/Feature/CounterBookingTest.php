<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\HeldCart;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\FeatureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * Advance booking (feature advance_booking): a booking is an ordinary sale with the advance as the payment and the rest on the
 * customer's name; the Bookings page lists it, collects the rest through the one payment path and hands it over.
 */
class CounterBookingTest extends TestCase
{
    use CreatesShops, RefreshDatabase;

    private function shopWith(bool $feature = true): array
    {
        [$shop, $owner] = $this->createShopWithOwner(['cash_balance' => 0]);
        if ($feature) {
            $this->grantFeature($shop, 'advance_booking');
        }
        $product = Product::withoutGlobalScopes()->create(['shop_id' => $shop->id, 'name' => 'Chelsea CH-1', 'price' => 2800, 'cost' => 1500, 'stock' => 5]);

        return [$shop, $owner, $product];
    }

    private function book($owner, Product $p, array $extra = [], float $advance = 1000)
    {
        return $this->actingAs($owner, 'web')->postJson('/app/pos/checkout', array_merge([
            'client_uuid' => (string) Str::uuid(),
            'items' => [['product_id' => $p->id, 'qty' => 1]],
            'payments' => $advance > 0 ? [['method' => 'cash', 'amount' => $advance]] : [],
            'customer_phone' => '01711112222', 'customer_name' => 'Shapla',
            'booking' => true, 'booking_date' => now()->addDays(2)->toDateString(),
        ], $extra));
    }

    public function test_a_booking_is_a_normal_sale_tagged_with_the_advance_in_cash_and_the_rest_as_due(): void
    {
        [$shop, $owner, $p] = $this->shopWith();

        $this->book($owner, $p)->assertOk();

        $booking = Booking::withoutGlobalScopes()->where('shop_id', $shop->id)->firstOrFail();
        $this->assertSame('open', $booking->status);
        $this->assertSame(now()->addDays(2)->toDateString(), $booking->expected_date->toDateString());
        $customer = Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->firstOrFail();
        $this->assertEquals(1800, (float) $customer->due);          // 2800 - 1000 advance
        $this->assertEquals(1000, (float) $shop->fresh()->cash_balance);
        $this->assertEquals(4, (float) $p->fresh()->stock);          // the pair is set aside at once
    }

    public function test_the_flag_is_ignored_when_the_shop_does_not_have_the_feature(): void
    {
        [$shop, $owner, $p] = $this->shopWith(false);

        $this->book($owner, $p)->assertOk();

        $this->assertSame(0, Booking::withoutGlobalScopes()->count());
        $this->actingAs($owner, 'web')->get('/app/bookings')->assertStatus(403)->assertDontSee('Bookings/Index');
    }

    public function test_a_booking_needs_a_customer_and_something_left_to_pay(): void
    {
        [, $owner, $p] = $this->shopWith();

        $this->book($owner, $p, ['customer_phone' => '', 'customer_name' => ''])->assertStatus(422);
        $this->book($owner, $p, [], 2800)->assertStatus(422);        // fully paid = not a booking
        $this->assertSame(0, Booking::withoutGlobalScopes()->count());
        $this->assertEquals(5, (float) $p->fresh()->stock);          // the refused attempts sold nothing
    }

    public function test_the_page_lists_the_booking_with_its_balance_and_marks_a_late_one(): void
    {
        [, $owner, $p] = $this->shopWith();
        $this->book($owner, $p, ['booking_date' => now()->subDay()->toDateString()])->assertOk();

        $this->actingAs($owner, 'web')->get('/app/bookings')->assertOk()->assertInertia(fn ($page) => $page
            ->component('App/Bookings/Index')
            ->where('openCount', 1)
            ->where('bookings.data.0.balance', 1800)
            ->where('bookings.data.0.paid', 1000)
            ->where('bookings.data.0.overdue', true)
            ->where('bookings.data.0.customer.name', 'Shapla'));
    }

    public function test_collecting_part_then_the_rest_hands_it_over_and_goes_to_the_invoice(): void
    {
        [$shop, $owner, $p] = $this->shopWith();
        $this->book($owner, $p)->assertOk();
        $booking = Booking::withoutGlobalScopes()->firstOrFail();

        $this->actingAs($owner, 'web')->post("/app/bookings/{$booking->id}/collect", ['amount' => 500, 'method' => 'cash'])->assertSessionHasNoErrors();
        $this->assertSame('open', $booking->fresh()->status);
        $this->assertEquals(1300, $booking->fresh()->load('sale.payments')->balance());

        $res = $this->actingAs($owner, 'web')->post("/app/bookings/{$booking->id}/collect", ['amount' => 1300, 'method' => 'bkash']);
        $res->assertRedirect(route('app.sales.show', $booking->sale_id));

        $this->assertSame('delivered', $booking->fresh()->status);
        $this->assertNotNull($booking->fresh()->delivered_at);
        $this->assertEquals(0, (float) Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->firstOrFail()->due);
        $this->assertEquals(1500, (float) $shop->fresh()->cash_balance);   // 1000 advance + 500
        $this->assertEquals(1300, (float) $shop->fresh()->bank_balance);
        $this->assertEquals(1800, (float) Payment::withoutGlobalScopes()->where('sale_id', $booking->sale_id)->sum('amount')); // every collection is tagged to THIS invoice
    }

    public function test_one_cannot_collect_more_than_the_balance(): void
    {
        [$shop, $owner, $p] = $this->shopWith();
        $this->book($owner, $p)->assertOk();
        $booking = Booking::withoutGlobalScopes()->firstOrFail();

        $this->actingAs($owner, 'web')->post("/app/bookings/{$booking->id}/collect", ['amount' => 1801, 'method' => 'cash'])->assertSessionHasErrors('amount');
        $this->assertEquals(1000, (float) $shop->fresh()->cash_balance);
        $this->assertSame('open', $booking->fresh()->status);
    }

    public function test_handing_over_with_the_balance_still_owed_leaves_it_as_the_customers_due(): void
    {
        [$shop, $owner, $p] = $this->shopWith();
        $this->book($owner, $p)->assertOk();
        $booking = Booking::withoutGlobalScopes()->firstOrFail();

        $this->actingAs($owner, 'web')->post("/app/bookings/{$booking->id}/deliver-with-due")->assertRedirect(route('app.sales.show', $booking->sale_id));

        $this->assertSame('delivered', $booking->fresh()->status);
        $this->assertEquals(1800, (float) Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->firstOrFail()->due);
        $this->assertEquals(1000, (float) $shop->fresh()->cash_balance);
    }

    public function test_another_shop_cannot_see_or_collect_a_booking(): void
    {
        [, $owner, $p] = $this->shopWith();
        $this->book($owner, $p)->assertOk();
        $booking = Booking::withoutGlobalScopes()->firstOrFail();
        [$other, $otherOwner] = $this->createShopWithOwner();
        $this->grantFeature($other, 'advance_booking');

        $this->actingAs($otherOwner, 'web')->get('/app/bookings')->assertOk()->assertInertia(fn ($page) => $page->where('openCount', 0)->where('bookings.data', []));
        $this->actingAs($otherOwner, 'web')->post("/app/bookings/{$booking->id}/collect", ['amount' => 100])->assertNotFound();
        $this->assertEquals(1800, (float) Customer::withoutGlobalScopes()->firstOrFail()->due);
    }

    public function test_a_held_cart_carries_who_it_is_for_and_how_many_pieces(): void
    {
        [$shop, $owner] = $this->shopWith();
        HeldCart::withoutGlobalScopes()->create(['shop_id' => $shop->id, 'cart_data' => ['cart' => [['product_id' => 1, 'qty' => 2], ['product_id' => 2, 'qty' => 1]], 'discount' => 0, 'customer_phone' => '01799998888', 'customer_name' => 'Rahim']]);

        $this->actingAs($owner, 'web')->get('/app/pos')->assertOk()->assertInertia(fn ($page) => $page
            ->where('heldCarts.0.who', 'Rahim 01799998888')
            ->where('heldCarts.0.pieces', 3));
    }
    public function test_cancelling_a_booking_is_voiding_its_invoice_the_page_drops_it_and_the_money_walks_back(): void
    {
        [$shop, $owner, $p] = $this->shopWith();
        $this->book($owner, $p)->assertOk();
        $booking = Booking::withoutGlobalScopes()->firstOrFail();
        // the customer also paid 500 of the rest before cancelling
        $this->actingAs($owner, 'web')->post("/app/bookings/{$booking->id}/collect", ['amount' => 500, 'method' => 'cash'])->assertSessionHasNoErrors();
        $this->assertEquals(1500, (float) $shop->fresh()->cash_balance);

        $this->actingAs($owner, 'web')->delete("/app/sales/{$booking->sale_id}", ['reason' => 'customer cancelled the booking'])->assertRedirect();

        $this->actingAs($owner, 'web')->get('/app/bookings')->assertOk()->assertInertia(fn ($page) => $page->where('openCount', 0)->where('bookings.data', []));
        $customer = Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->firstOrFail();
        $this->assertEquals(0, (float) $customer->due);                 // the unpaid rest is gone with the bill
        $this->assertEquals(500, (float) $customer->advance_balance);   // the 500 collected LATER on this invoice becomes the customer's store credit (SaleReversal::releaseDue)
        $this->assertEquals(500, (float) $shop->fresh()->cash_balance); // the 1000 taken at the counter is reversed (handed back); the 500 left in the drawer IS the customer's credit — no taka vanished
        $this->assertEquals(5, (float) $p->fresh()->stock);             // the pair is back on the shelf
    }
}
