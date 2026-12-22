<?php

namespace Tests\Feature\Billing;

use App\Models\User;
use App\Services\Billing\TestCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class TestCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/v1/billing/checkout';

    private const SELECTION = ['plan_id' => 'pro', 'interval' => 'month'];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'billing.checkout_enabled' => true,
            'billing.stripe.enabled' => true,
            'billing.stripe.mode' => 'test',
            'billing.stripe.test' => [
                'account_id' => 'acct_Fictional',
                'secret_key' => 'sk_test_Fictional',
                'webhook_secret' => 'whsec_Fictional',
                'currency' => 'GBP',
                'approved_pro_prices' => [
                    'month' => ['price_id' => 'price_Month', 'amount_minor' => 100],
                    'year' => ['price_id' => 'price_Year', 'amount_minor' => 1000],
                ],
            ],
        ]);
        Route::prefix('api')->middleware('api')->group(base_path('routes/api.php'));
        Route::getRoutes()->refreshNameLookups();
        $this->withHeaders(['Origin' => 'http://localhost:3000']);
        Http::preventStrayRequests();
    }

    public function test_authentication_and_current_session_are_required(): void
    {
        Http::fake();
        $this->postJson(self::ENDPOINT, self::SELECTION)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['auth_version' => 2]), 'web')
            ->withSession(['auth_version' => 1])
            ->postJson(self::ENDPOINT, self::SELECTION)->assertUnauthorized();
        $this->assertDatabaseCount('test_checkouts', 0);
        Http::assertNothingSent();
    }

    public function test_only_an_eligible_browser_session_sees_sandbox_prices(): void
    {
        Http::fake();
        $user = User::factory()->create();
        $overview = '/api/v1/me/billing';
        $this->actingAs($user, 'web')->getJson($overview)->assertOk()
            ->assertJsonPath('data.catalogue.billing_available', true)
            ->assertJsonPath('data.catalogue.plans.1.price', ['amount_minor' => 100, 'currency' => 'GBP'])
            ->assertJsonPath('data.catalogue.plans.2.price', ['amount_minor' => 1000, 'currency' => 'GBP'])
            ->assertJsonPath('data.enforcement_enabled', false)
            ->assertJsonMissingPath('data.catalogue.plans.1.price.price_id');

        $this->getJson('/api/v1/billing/plans')->assertOk()
            ->assertJsonPath('billing_available', false)->assertJsonPath('plans.1.price', null);
        $this->getJson($overview, ['Origin' => 'http://example.test'])->assertOk()
            ->assertJsonPath('data.catalogue.billing_available', false);

        config(['billing.checkout_enabled' => false]);
        $this->getJson($overview)->assertOk()->assertJsonPath('data.catalogue.billing_available', false);
        config(['billing.checkout_enabled' => true, 'billing.stripe.mode' => 'live']);
        $this->getJson($overview)->assertOk()->assertJsonPath('data.catalogue.billing_available', false);
        Http::assertNothingSent();
    }

    #[DataProvider('unsafeSelections')]
    public function test_rejects_untrusted_selection(array $selection): void
    {
        Http::fake();
        $this->actingAs(User::factory()->create(), 'web')
            ->postJson(self::ENDPOINT, $selection)->assertUnprocessable();
        Http::assertNothingSent();
        $this->assertDatabaseCount('test_checkouts', 0);
    }

    public static function unsafeSelections(): array
    {
        return [
            [['plan_id' => 'free', 'interval' => 'month']],
            [['plan_id' => 'pro', 'interval' => 'week']],
            [self::SELECTION + ['price_id' => 'price_Arbitrary']],
            [self::SELECTION + ['success_url' => 'https://example.com/']],
            [self::SELECTION + ['user_id' => 'some-other-account']],
        ];
    }

    #[DataProvider('blockedConfigurations')]
    public function test_unsuitable_configuration_does_not_call_stripe(string $key, mixed $value, int $status): void
    {
        Http::fake();
        config([$key => $value]);
        $this->actingAs(User::factory()->create(), 'web')
            ->postJson(self::ENDPOINT, self::SELECTION)->assertStatus($status);
        Http::assertNothingSent();
        $this->assertDatabaseCount('test_checkouts', 0);
    }

    public static function blockedConfigurations(): array
    {
        return [
            ['billing.checkout_enabled', false, 404],
            ['billing.stripe.mode', 'live', 503],
            ['billing.stripe.test.secret_key', null, 503],
            ['billing.stripe.test.secret_key', 'sk_live_Fictional', 503],
            ['billing.stripe.test.approved_pro_prices', [], 503],
            ['billing.stripe.live.webhook_secret', 'whsec_Fictional', 503],
            ['billing.stripe.test.currency', null, 503],
            ['billing.stripe.test.currency', ' gbp', 503],
            ['billing.stripe.test.currency', 'JPY', 503],
        ];
    }

    #[DataProvider('blockedAccounts')]
    public function test_ineligible_account_cannot_reserve_checkout(array $coverage): void
    {
        Http::fake();
        $user = User::factory()->create();
        if ($coverage === []) {
            DB::table('billing_customers')->insert([
                'id' => Str::uuid(),
                'user_id' => $user->id,
                'provider_account_id' => 'acct_Fictional',
                'provider_customer_id' => 'cus_Legacy',
            ]);
        } else {
            DB::table('account_entitlements')->updateOrInsert(['user_id' => $user->id], $coverage);
        }

        $this->actingAs($user, 'web')->postJson(self::ENDPOINT, self::SELECTION)->assertConflict();
        $this->getJson('/api/v1/me/billing')->assertOk()->assertJsonPath('data.catalogue.billing_available', false);
        Http::assertNothingSent();
        $this->assertDatabaseCount('test_checkouts', 0);
    }

    public static function blockedAccounts(): array
    {
        return [
            'legacy mapping' => [[]],
            'suspended' => [['suspended_at' => '2026-01-01 00:00:00']],
            'revoked' => [['revoked_at' => '2026-01-01 00:00:00']],
            'already paid' => [['coverage_starts_at' => '2020-01-01 00:00:00', 'paid_through_at' => '2099-01-01 00:00:00']],
        ];
    }

    #[DataProvider('intervals')]
    public function test_checkout_reuses_an_open_session_without_changing_entitlements(string $interval): void
    {
        Notification::fake();
        $this->fakeStripe($interval);
        $user = User::factory()->create();
        $coverage = DB::table('account_entitlements')->get()->all();
        $selection = ['plan_id' => 'pro', 'interval' => $interval];

        $first = $this->actingAs($user, 'web')->postJson(self::ENDPOINT, $selection)
            ->assertOk()->assertJsonPath('session_id', 'cs_test_Fictional');
        $this->assertStringContainsString('no-store', $first->headers->get('Cache-Control'));
        $this->postJson(self::ENDPOINT, $selection)->assertOk()->assertExactJson($first->json());

        $this->assertDatabaseCount('test_checkouts', 1);
        $this->assertDatabaseHas('test_checkouts', ['user_id' => $user->id, 'customer_id' => 'cus_Fictional']);
        $this->assertDatabaseCount('billing_customers', 0);
        $this->assertEquals($coverage, DB::table('account_entitlements')->get()->all());
        $this->assertDatabaseCount('card_retention_selections', 0);
        $this->assertDatabaseCount('cards', 0);
        Notification::assertNothingSent();
        $this->assertCount(2, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }

    public static function intervals(): array
    {
        return [['month'], ['year']];
    }

    #[TestWith(['GBP'])]
    #[TestWith(['gbp'])]
    public function test_checkout_and_signed_payment_use_one_currency_configuration(string $currency): void
    {
        $this->freezeTime();
        $secret = 'whsec_FictionalOfflineWebhook';
        config([
            'billing.test_webhooks_enabled' => true,
            'billing.stripe.test.webhook_secret' => $secret,
            'billing.stripe.test.currency' => $currency,
        ]);
        Route::prefix('api')->middleware('api')->group(base_path('routes/api.php'));
        $this->fakeStripe('month');

        $owner = User::factory()->create();
        $this->actingAs($owner, 'web')->postJson(self::ENDPOINT, self::SELECTION)->assertOk();
        $reservation = DB::table('test_checkouts')->where('user_id', $owner->id)->first();
        $timestamp = now()->timestamp;
        $deliver = function (string $id, string $type, array $object) use ($reservation, $timestamp, $secret) {
            $body = json_encode([
                'id' => $id, 'object' => 'event', 'type' => $type, 'api_version' => '2025-02-24.acacia',
                'livemode' => false, 'created' => $timestamp,
                'data' => ['object' => $object + ['livemode' => false, 'customer' => $reservation->customer_id, 'subscription' => 'sub_Fictional']],
            ], JSON_THROW_ON_ERROR);
            $signature = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

            return $this->call('POST', '/api/v1/billing/stripe/webhook', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature,
            ], $body);
        };
        $deliver('evt_Completion', 'checkout.session.completed', [
            'object' => 'checkout.session', 'id' => $reservation->session_id, 'mode' => 'subscription',
            'status' => 'complete', 'client_reference_id' => $reservation->attempt_id,
        ])->assertNoContent();
        $this->assertDatabaseHas('stripe_test_checkout_associations', [
            'provider_session_id' => $reservation->session_id, 'provider_subscription_id' => 'sub_Fictional',
        ]);
        $this->getJson('/api/v1/me/billing')->assertJsonPath('data.effective_plan', 'free');

        $end = now()->addDays(30);
        $invoice = [
            'object' => 'invoice', 'id' => 'in_Fictional', 'billing_reason' => 'subscription_create',
            'collection_method' => 'charge_automatically', 'paid' => true, 'status' => 'paid',
            'paid_out_of_band' => false, 'payment_intent' => 'pi_Fictional', 'charge' => 'ch_Fictional',
            'currency' => 'gbp', 'amount_due' => 100, 'amount_paid' => 100, 'amount_remaining' => 0,
            'lines' => ['object' => 'list', 'has_more' => false, 'data' => [[
                'object' => 'line_item', 'type' => 'subscription', 'subscription' => 'sub_Fictional',
                'proration' => false, 'quantity' => 1, 'amount' => 100, 'currency' => 'gbp',
                'price' => $this->monthPrice() + ['object' => 'price'],
                'period' => ['start' => $timestamp, 'end' => $end->timestamp],
            ]]],
        ];
        $mismatched = array_replace_recursive($invoice, [
            'currency' => 'eur', 'lines' => ['data' => [['currency' => 'eur', 'price' => ['currency' => 'eur']]]],
        ]);
        $deliver('evt_WrongCurrency', 'invoice.paid', $mismatched)->assertUnprocessable();
        $this->assertDatabaseCount('billing_periods', 0);

        $deliver('evt_Paid', 'invoice.paid', $invoice)->assertNoContent();
        $this->assertDatabaseHas('billing_periods', ['provider_invoice_id' => 'in_Fictional', 'verified_paid' => true]);
        $this->assertSame($end->timestamp, $owner->accountEntitlement()->firstOrFail()->paid_through_at->timestamp);
        $this->getJson('/api/v1/me/billing')->assertJsonPath('data.effective_plan', 'pro');
        $this->assertSame($currency, config('billing.stripe.test.currency'));
        Http::assertSentCount(4);
    }

    public function test_timeout_replays_customer_with_the_same_key(): void
    {
        $this->fakeStripe('month', customerTimeout: true);
        $this->actingAs(User::factory()->create(), 'web')
            ->postJson(self::ENDPOINT, self::SELECTION)->assertServiceUnavailable();
        $reservation = DB::table('test_checkouts')->first();
        $this->assertNull($reservation->customer_id);
        $this->postJson(self::ENDPOINT, self::SELECTION)->assertOk();
        $this->assertDatabaseHas('test_checkouts', ['attempt_id' => $reservation->attempt_id, 'customer_id' => 'cus_Fictional']);
    }

    public function test_wrong_customer_ownership_never_reaches_checkout(): void
    {
        $this->fakeStripe('month', wrongOwner: true);
        $this->actingAs(User::factory()->create(), 'web')
            ->postJson(self::ENDPOINT, self::SELECTION)->assertServiceUnavailable();
        $this->assertNull(DB::table('test_checkouts')->value('customer_id'));
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }

    public function test_malformed_checkout_url_is_never_returned(): void
    {
        $this->fakeStripe('month', checkoutUrl: 'https://checkout.stripe.com.example.com/c/pay/cs_test_Fictional');
        $this->actingAs(User::factory()->create(), 'web')
            ->postJson(self::ENDPOINT, self::SELECTION)->assertServiceUnavailable()
            ->assertJsonMissingPath('url');
    }

    public function test_in_flight_duplicate_uses_the_same_customer_and_session_keys(): void
    {
        $user = User::factory()->create();
        $this->fakeStripe('month', duringCustomer: function () use ($user): void {
            $this->assertSame('cs_test_Fictional', app(TestCheckout::class)->create($user, self::SELECTION)['session_id']);
        });
        $this->actingAs($user, 'web')->postJson(self::ENDPOINT, self::SELECTION)->assertOk();
        $this->assertDatabaseCount('test_checkouts', 1);
        $posts = Http::recorded(fn (Request $request) => $request->method() === 'POST');
        $this->assertCount(4, $posts);
        $this->assertCount(2, $posts->map(fn (array $pair) => $pair[0]->header('Idempotency-Key')[0])->unique());
    }

    public function test_provider_success_followed_by_database_failure_replays_the_same_session(): void
    {
        $this->fakeStripe('month');
        $failWrite = true;
        DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$failWrite): void {
            if ($failWrite && str_starts_with($query, 'update "test_checkouts" set "session_id"')
                && in_array('cs_test_Fictional', $bindings, true)) {
                $failWrite = false;
                throw new RuntimeException('Simulated identifier write failure.');
            }
        });
        $this->actingAs(User::factory()->create(), 'web')
            ->postJson(self::ENDPOINT, self::SELECTION)->assertInternalServerError();
        $slot = DB::table('test_checkouts')->first();
        $this->assertSame('cus_Fictional', $slot->customer_id);
        $this->assertNull($slot->session_id);
        $this->postJson(self::ENDPOINT, self::SELECTION)->assertOk();
        $this->assertDatabaseHas('test_checkouts', ['attempt_id' => $slot->attempt_id, 'session_id' => 'cs_test_Fictional']);
        $sessions = Http::recorded(fn (Request $request) => $request->url() === 'https://api.stripe.com/v1/checkout/sessions')->values();
        $this->assertCount(2, $sessions);
        $this->assertSame($sessions[0][0]->data(), $sessions[1][0]->data());
    }

    public function test_legacy_reservation_replays_with_its_original_return_urls(): void
    {
        $user = User::factory()->create();
        $attempt = (string) Str::uuid();
        DB::table('test_checkouts')->insert([
            'user_id' => $user->id, 'stripe_account' => 'acct_Fictional', 'price_id' => 'price_Month',
            'attempt_id' => $attempt, 'customer_id' => 'cus_Fictional', 'expires_at' => time() + 7200,
        ]);
        $this->fakeStripe('month', legacyReturn: true);
        $this->actingAs($user, 'web')->postJson(self::ENDPOINT, self::SELECTION)->assertOk();
        $this->assertDatabaseHas('test_checkouts', ['attempt_id' => $attempt, 'session_id' => 'cs_test_Fictional']);
    }

    public function test_abandoned_unknown_outcome_cannot_start_a_new_attempt(): void
    {
        $this->fakeStripe('month', customerTimeout: true);
        $this->actingAs(User::factory()->create(), 'web')
            ->postJson(self::ENDPOINT, self::SELECTION)->assertServiceUnavailable();
        $slot = DB::table('test_checkouts')->first();
        DB::table('test_checkouts')->update(['expires_at' => time() - 1]);
        $this->postJson(self::ENDPOINT, self::SELECTION)->assertConflict();
        $this->assertDatabaseHas('test_checkouts', ['attempt_id' => $slot->attempt_id, 'session_id' => null]);
    }

    #[DataProvider('terminalStatuses')]
    public function test_only_confirmed_expiry_allows_another_attempt(string $status, int $expectedStatus): void
    {
        $this->fakeStripe('month', retrievedStatus: $status);
        $this->actingAs(User::factory()->create(), 'web')
            ->postJson(self::ENDPOINT, self::SELECTION)->assertOk();
        $slot = DB::table('test_checkouts')->first();
        $this->postJson(self::ENDPOINT, self::SELECTION)->assertStatus($expectedStatus);
        $nextSlot = DB::table('test_checkouts')->first();
        $this->assertSame($slot->customer_id, $nextSlot->customer_id);
        if ($status === 'expired') {
            $this->assertNotSame($slot->attempt_id, $nextSlot->attempt_id);
        } else {
            $this->assertSame($slot->attempt_id, $nextSlot->attempt_id);
        }
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/customers')));
    }

    public static function terminalStatuses(): array
    {
        return [['expired', 200], ['complete', 409]];
    }

    #[DataProvider('providerPriceFailures')]
    public function test_invalid_provider_price_does_not_reserve_or_create_stripe_objects(?array $overrides): void
    {
        $this->fakeStripe('month', priceOverrides: $overrides);
        $this->actingAs(User::factory()->create(), 'web')
            ->postJson(self::ENDPOINT, self::SELECTION)->assertServiceUnavailable();
        $this->assertDatabaseCount('test_checkouts', 0);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');

        $this->postJson(self::ENDPOINT, self::SELECTION)->assertOk();
        $this->assertDatabaseCount('test_checkouts', 1);
    }

    public static function providerPriceFailures(): array
    {
        return [
            'inactive' => [['active' => false]],
            'amount' => [['unit_amount' => 200]],
            'currency' => [['currency' => 'usd']],
            'interval' => [['recurring' => ['interval' => 'year']]],
            'timeout' => [null],
        ];
    }

    public function test_configuration_change_during_price_validation_creates_no_reservation(): void
    {
        $this->fakeStripe('month', duringPrice: function (): void {
            config(['billing.stripe.test.approved_pro_prices.month.amount_minor' => 200]);
        });
        $this->actingAs(User::factory()->create(), 'web')
            ->postJson(self::ENDPOINT, self::SELECTION)->assertServiceUnavailable();
        $this->assertDatabaseCount('test_checkouts', 0);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_invalid_replacement_price_preserves_expired_reservation(): void
    {
        $invalidPrice = false;
        $this->fakeStripe('month', retrievedStatus: 'expired', duringPrice: function () use (&$invalidPrice): array {
            return $invalidPrice ? ['active' => false] : [];
        });
        $this->actingAs(User::factory()->create(), 'web')
            ->postJson(self::ENDPOINT, self::SELECTION)->assertOk();
        $slot = DB::table('test_checkouts')->first();
        $invalidPrice = true;
        $this->postJson(self::ENDPOINT, self::SELECTION)->assertServiceUnavailable();
        $this->assertEquals($slot, DB::table('test_checkouts')->first());
        $this->assertCount(2, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }

    private function monthPrice(): array
    {
        return [
            'id' => 'price_Month', 'livemode' => false, 'active' => true, 'type' => 'recurring',
            'currency' => 'gbp', 'unit_amount' => 100, 'billing_scheme' => 'per_unit',
            'recurring' => ['interval' => 'month', 'interval_count' => 1, 'usage_type' => 'licensed'],
        ];
    }

    private function fakeStripe(string $interval, bool $customerTimeout = false, bool $wrongOwner = false, string $checkoutUrl = 'https://checkout.stripe.com/c/pay/cs_test_Fictional#fictional', ?\Closure $duringCustomer = null, string $retrievedStatus = 'open', ?array $priceOverrides = [], ?\Closure $duringPrice = null, bool $legacyReturn = false): void
    {
        Http::fake(function (Request $request) use ($interval, &$customerTimeout, $wrongOwner, $checkoutUrl, &$duringCustomer, $retrievedStatus, &$priceOverrides, $duringPrice, $legacyReturn) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer sk_test_Fictional'));
            $this->assertSame('api.stripe.com', parse_url($request->url(), PHP_URL_HOST));
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/v1/account') {
                return Http::response(['id' => 'acct_Fictional']);
            }

            $price = $interval === 'month' ? 'price_Month' : 'price_Year';
            if ($path === '/v1/prices/'.$price) {
                $overrides = $priceOverrides;
                $priceOverrides = [];
                if ($overrides === null) {
                    throw new ConnectionException('fictional Price lookup timeout');
                }

                return Http::response(array_replace_recursive($this->monthPrice(), [
                    'id' => $price,
                    'unit_amount' => $interval === 'month' ? 100 : 1000,
                    'recurring' => ['interval' => $interval],
                ], $overrides, $duringPrice?->__invoke() ?? []));
            }

            $reservation = DB::table('test_checkouts')->first();
            if ($path === '/v1/customers') {
                $this->assertTrue($request->hasHeader('Idempotency-Key', 'nought-customer-'.$reservation->attempt_id));
                $this->assertSame($reservation->user_id, $request['metadata']['nought_account']);
                if ($duringCustomer !== null) {
                    $callback = $duringCustomer;
                    $duringCustomer = null;
                    $callback();
                }
                if ($customerTimeout) {
                    $customerTimeout = false;

                    throw new ConnectionException('fictional timeout');
                }

                return Http::response([
                    'id' => 'cus_Fictional', 'livemode' => false,
                    'metadata' => $wrongOwner ? ['nought_account' => 'other'] : $request['metadata'],
                ]);
            }

            if ($request->method() === 'POST') {
                $this->assertSame('/v1/checkout/sessions', $path);
                $this->assertTrue($request->hasHeader('Idempotency-Key', 'nought-checkout-'.$reservation->attempt_id));
                $this->assertSame($price, $request['line_items'][0]['price']);
                $this->assertSame('cus_Fictional', $request['customer']);
                $this->assertSame('http://localhost:3000/'.($legacyReturn ? '' : 'dashboard/billing?checkout=returned'), $request['success_url']);
                $this->assertSame('http://localhost:3000/'.($legacyReturn ? '' : 'dashboard/billing?checkout=cancelled'), $request['cancel_url']);
            } else {
                $this->assertSame('/v1/checkout/sessions/cs_test_Fictional', $path);
            }

            return Http::response([
                'id' => 'cs_test_Fictional', 'livemode' => false,
                'status' => $request->method() === 'POST' ? 'open' : $retrievedStatus,
                'mode' => 'subscription', 'customer' => 'cus_Fictional',
                'client_reference_id' => $reservation->attempt_id,
                'expires_at' => (int) $reservation->expires_at,
                'url' => $checkoutUrl,
            ]);
        });
    }
}
