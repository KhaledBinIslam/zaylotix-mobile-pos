<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Sale;
use App\Models\User;
use App\Models\WhatsappBulkLog;
use App\Models\WhatsappCredential;
use App\Support\WhatsappInvoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/** A sale's memo from the shop's own WhatsApp Business number (feature whatsapp_api_invoice), and bulk sends at a real list size. */
class WhatsappInvoiceTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    private function connectedShop(array $extra = ['invoice_template' => 'invoice_memo', 'invoice_language' => 'en']): array
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->grantFeature($shop, 'whatsapp_api_invoice');
        WhatsappCredential::create([
            'shop_id' => $shop->id,
            'credentials' => ['phone_number_id' => '123456', 'access_token' => 'test-token', ...$extra],
            'is_active' => true,
        ]);

        return [$shop, $owner];
    }

    private function sale($shop, $owner, ?string $phone = '01712345678'): Sale
    {
        $customer = Customer::create(['shop_id' => $shop->id, 'name' => "Karim\nMia", 'phone' => $phone]);
        $sale = Sale::forceCreate([
            'shop_id' => $shop->id, 'user_id' => $owner->id, 'customer_id' => $customer->id,
            'invoice_no' => 'INV-1001', 'date' => '2026-12-15', 'time' => '10:30', 'subtotal' => 2500, 'total' => 2500, 'payment_mode' => 'split',
        ]);
        $sale->items()->forceCreate(['shop_id' => $shop->id, 'product_name' => 'School Shoe', 'variant_label' => '38, Black', 'qty' => 2, 'price' => 1250, 'cost' => 800]);
        $sale->payments()->forceCreate(['shop_id' => $shop->id, 'method' => 'cash', 'amount' => 2000]);

        return $sale;
    }

    private function send(User $user, Sale $sale)
    {
        return $this->actingAs($user, 'web')->postJson("/app/sales/{$sale->id}/whatsapp");
    }

    public function test_the_memo_goes_to_the_customer_as_the_approved_template(): void
    {
        [$shop, $owner] = $this->connectedShop();
        $sale = $this->sale($shop, $owner);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);

        $this->send($owner, $sale)->assertOk()->assertJson(['ok' => true]);

        Http::assertSent(function ($request) use ($shop) {
            $params = array_column($request['template']['components'][0]['parameters'], 'text');

            return $request->url() === 'https://graph.facebook.com/v23.0/123456/messages'
                && $request->hasHeader('Authorization', 'Bearer test-token')
                && $request['to'] === '8801712345678'
                && $request['template']['name'] === 'invoice_memo'
                && $request['template']['language']['code'] === 'en'
                && $params === ['Karim Mia', $shop->name_en ?: $shop->name, 'INV-1001', '15 Dec 2026', 'School Shoe (38, Black) x2', '৳2,500', '৳500'];
        });
    }

    public function test_a_double_tap_sends_once(): void
    {
        [$shop, $owner] = $this->connectedShop();
        $sale = $this->sale($shop, $owner);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);

        $this->send($owner, $sale)->assertOk();
        $this->send($owner, $sale)->assertStatus(429);

        Http::assertSentCount(1);
    }

    public function test_a_rejected_send_reports_metas_reason_and_can_be_retried(): void
    {
        [$shop, $owner] = $this->connectedShop();
        $sale = $this->sale($shop, $owner);
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['error' => ['message' => 'Template name does not exist']], 400)
            ->push(['messages' => [['id' => 'wamid.2']]])]);

        $this->send($owner, $sale)->assertStatus(422)->assertJson(['message' => 'Template name does not exist']);
        $this->send($owner, $sale)->assertOk();
    }

    public function test_nothing_is_sent_without_a_named_invoice_template(): void
    {
        [$shop, $owner] = $this->connectedShop([]);
        $sale = $this->sale($shop, $owner);
        Http::fake();

        $this->assertNull(WhatsappInvoice::credentialsFor($shop->id));
        $this->send($owner, $sale)->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_nothing_is_sent_while_the_connection_is_switched_off(): void
    {
        [$shop, $owner] = $this->connectedShop();
        WhatsappCredential::withoutGlobalScopes()->where('shop_id', $shop->id)->update(['is_active' => false]);
        Http::fake();

        $this->send($owner, $this->sale($shop, $owner))->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_nothing_is_sent_for_a_bill_without_a_phone(): void
    {
        [$shop, $owner] = $this->connectedShop();
        Http::fake();

        $this->send($owner, $this->sale($shop, $owner, null))->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_the_route_needs_the_feature(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        Http::fake();

        $this->send($owner, $this->sale($shop, $owner))->assertStatus(403);
        Http::assertNothingSent();
    }

    public function test_another_shops_bill_cannot_be_sent(): void
    {
        [$shopA, $ownerA] = $this->connectedShop();
        [$shopB, $ownerB] = $this->connectedShop();
        $saleB = $this->sale($shopB, $ownerB);
        Http::fake();

        $this->assertContains($this->send($ownerA, $saleB)->status(), [403, 404]);
        Http::assertNothingSent();
    }

    public function test_staff_need_pos_or_sales_history_permission(): void
    {
        [$shop, $owner] = $this->connectedShop();
        $sale = $this->sale($shop, $owner);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        $make = fn (array $perms) => User::create(['shop_id' => $shop->id, 'name' => 'Staff', 'phone' => '019'.random_int(10000000, 99999999), 'password' => 'password', 'role' => 'staff', 'permissions' => $perms, 'lang' => 'bn']);

        $this->send($make(['stock']), $sale)->assertStatus(403);
        Http::assertNothingSent();
        $this->send($make(['pos']), $sale)->assertOk();
    }

    public function test_pages_are_told_to_use_the_api_only_when_it_is_really_ready(): void
    {
        [$ready, $readyOwner] = $this->connectedShop();
        [$noTemplate, $noTemplateOwner] = $this->connectedShop([]);
        [$plain, $plainOwner] = $this->createShopWithOwner();

        $this->actingAs($readyOwner, 'web')->get('/app/more')->assertInertia(fn ($p) => $p->where('whatsappInvoiceApi', true));
        $this->actingAs($noTemplateOwner, 'web')->get('/app/more')->assertInertia(fn ($p) => $p->where('whatsappInvoiceApi', false));
        $this->actingAs($plainOwner, 'web')->get('/app/more')->assertInertia(fn ($p) => $p->where('whatsappInvoiceApi', false));
    }

    public function test_owner_saves_the_invoice_template_with_the_connection(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        $this->actingAs($owner, 'web')->post('/app/whatsapp-business', [
            'phone_number_id' => '555', 'access_token' => 'tok', 'invoice_template' => 'invoice_memo', 'invoice_language' => 'bn',
        ])->assertRedirect();

        $this->assertSame('invoice_memo', WhatsappInvoice::credentialsFor($shop->id)['invoice_template']);
    }

    public function test_a_bulk_send_to_a_long_list_reaches_everyone_and_counts_failures(): void
    {
        [$shop, $owner] = $this->connectedShop();
        $this->grantFeature($shop, 'whatsapp_bulk');
        $ids = collect(range(1, 47))->map(fn ($i) => Customer::create(['shop_id' => $shop->id, 'name' => "C{$i}", 'phone' => sprintf('017000000%02d', $i)])->id);
        Http::fake(fn ($request) => $request['to'] === '8801700000007'
            ? Http::response(['error' => ['message' => 'not on WhatsApp']], 400)
            : Http::response(['messages' => [['id' => 'wamid']]]));

        $this->actingAs($owner, 'web')->post('/app/whatsapp-bulk/send', [
            'send_type' => 'template', 'template_name' => 'offer', 'language_code' => 'bn',
            'template_text' => "শীতের অফার\n২০% ছাড়", 'customer_ids' => $ids->all(),
        ])->assertRedirect();

        Http::assertSentCount(47);
        Http::assertSent(fn ($request) => array_column($request['template']['components'][0]['parameters'], 'text') === ['C1', 'শীতের অফার ২০% ছাড়']);
        $log = WhatsappBulkLog::sole();
        $this->assertSame([47, 46, 1], [$log->recipients_count, $log->sent_count, $log->failed_count]);
    }
}
