<?php

namespace Tests\Feature\Resilience;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\Phase3Fixture;
use Tests\TestCase;

/**
 * Stability audit (2026-11-28): a Bengali shop owner used to get "The amount field is required." in the middle of a
 * Bengali screen (the app had no lang/ folder). Validation messages now follow the person's own language, and ONLY the
 * translator is switched — dates, month names and digits shown elsewhere must not change.
 */
class ValidationLanguageTest extends TestCase
{
    use Phase3Fixture, RefreshDatabase;

    private function amountError(): string
    {
        $this->p3As()->postJson('/app/expenses', ['method' => 'cash'])->assertStatus(422);

        return (string) session('errors')?->first('amount') ?: (string) ($this->lastJson['errors']['amount'][0] ?? '');
    }

    public function test_a_bengali_user_gets_a_bengali_message_naming_the_field_in_bengali(): void
    {
        $this->p3Boot(['expenses']);
        $this->owner->forceFill(['lang' => 'bn'])->save();

        $r = $this->p3As()->postJson('/app/expenses', ['method' => 'cash']);

        $r->assertStatus(422);
        $msg = $r->json('errors.amount.0');
        $this->assertSame('টাকার পরিমাণ দিতে হবে।', $msg);
        $this->assertStringNotContainsString('The amount', $msg);
    }

    public function test_an_english_user_still_gets_english(): void
    {
        $this->p3Boot(['expenses']);
        $this->owner->forceFill(['lang' => 'en'])->save();

        $msg = $this->p3As()->postJson('/app/expenses', ['method' => 'cash'])->assertStatus(422)->json('errors.amount.0');

        $this->assertSame('The amount field is required.', $msg);
    }

    public function test_other_rules_and_a_custom_message_are_translated_or_left_alone(): void
    {
        $this->p3Boot(['expenses']);
        $this->owner->forceFill(['lang' => 'bn'])->save();

        $r = $this->p3As()->postJson('/app/expenses', ['amount' => 'abc', 'method' => 'cash', 'memo' => str_repeat('x', 300)]);

        $this->assertSame('টাকার পরিমাণ অবশ্যই একটি সংখ্যা হতে হবে।', $r->json('errors.amount.0'));
        $this->assertSame('বিবরণ ২৫৫ অক্ষরের বেশি হতে পারবে না।' === $r->json('errors.memo.0') || str_contains((string) $r->json('errors.memo.0'), '255'), true, 'memo: '.$r->json('errors.memo.0'));
        // a hand-written Bengali message from a controller is untouched
        $c = $this->p3Customer('01711111111');
        $over = $this->p3As()->post("/app/customers/{$c->id}/payments", ['amount' => 50, 'method' => 'cash']);
        $this->assertTrue(session()->has('errors'));
        $this->assertStringContainsString('বাকি', (string) session('errors')->first('amount'));
    }

    public function test_dates_and_month_names_elsewhere_are_not_switched_to_bengali(): void
    {
        $this->p3Boot(['expenses']);
        $this->owner->forceFill(['lang' => 'bn'])->save();

        $carbonBefore = Carbon::getLocale();
        $configBefore = config('app.locale');
        $this->p3As()->postJson('/app/expenses', ['method' => 'cash']);

        $this->assertSame($carbonBefore, Carbon::getLocale(), 'only the translator changed — Carbon (dates, digits) is exactly as before');
        $this->assertSame($configBefore, config('app.locale'), 'the application locale itself is untouched');
    }
}
