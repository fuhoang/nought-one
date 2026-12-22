<?php

namespace Tests\Feature\Billing;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TestPortalTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/v1/billing/portal';

    private const URL = 'https://billing.stripe.com/p/session/test_Fictional';

    private const PARAMETERS = ['configuration' => 'bpc_Approved', 'customer' => 'cus_Own', 'return_url' => 'http://localhost:3000/'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->withHeaders(['Origin' => 'http://localhost:3000']);
    }

    private function enable(): void
    {
        config(['billing.portal_enabled' => true, 'billing.portal_configuration' => 'bpc_Approved',
            'billing.stripe.mode' => 'test', 'billing.stripe.test.account_id' => 'acct_Test', 'billing.stripe.test.secret_key' => 'sk_test_Fictional']);
        Route::prefix('api')->middleware('api')->group(base_path('routes/api.php'));
        Route::getRoutes()->refreshNameLookups();
    }

    private function mapped(): User
    {
        $this->enable();
        $user = User::factory()->create();
        $this->actingAs($user, 'web');
        DB::table('test_checkouts')->insert(['user_id' => $user->id, 'stripe_account' => 'acct_Test', 'customer_id' => 'cus_Own',
            'attempt_id' => Str::uuid(), 'price_id' => 'price_Test', 'session_id' => 'cs_test_Own', 'expires_at' => time() + 7200]);

        return $user;
    }

    private function provisioned(): User
    {
        $user = $this->mapped();
        $reservation = DB::table('test_checkouts')->where('user_id', $user->id)->first();
        $customerId = Str::uuid();
        $subscriptionId = Str::uuid();
        DB::table('billing_customers')->insert([
            'id' => $customerId, 'user_id' => $user->id, 'test_webhook_owned' => true,
            'provider_account_id' => $reservation->stripe_account, 'provider_customer_id' => $reservation->customer_id,
        ]);
        DB::table('stripe_test_checkout_associations')->insert([
            'user_id' => $user->id, 'checkout_attempt_id' => $reservation->attempt_id,
            'provider_session_id' => $reservation->session_id, 'provider_subscription_id' => 'sub_Own',
            'provider_account_id' => $reservation->stripe_account, 'provider_customer_id' => $reservation->customer_id,
            'provider_price_id' => $reservation->price_id,
        ]);
        DB::table('billing_subscriptions')->insert([
            'id' => $subscriptionId, 'billing_customer_id' => $customerId,
            'provider_subscription_id' => 'sub_Own', 'provider_price_id' => $reservation->price_id,
        ]);
        DB::table('billing_periods')->insert([
            'billing_subscription_id' => $subscriptionId, 'provider_invoice_id' => 'in_Own',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(), 'verified_paid' => true, 'failed_renewal' => false,
        ]);

        return $user;
    }

    public function test_portal_is_disabled_by_default(): void
    {
        Http::fake();
        $this->postJson(self::ENDPOINT)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_checkout_is_disabled_with_portal_enabled(): void
    {
        Http::fake();
        $this->enable();
        $this->postJson('/api/v1/billing/checkout')->assertNotFound();
        $this->getJson('/api/v1/billing/plans')->assertJsonPath('billing_available', false);
        Http::assertNothingSent();
    }

    public function test_overview_checks_local_portal_prerequisites_without_creating_a_session(): void
    {
        $this->provisioned();
        $this->getJson('/api/v1/me/billing')->assertOk()->assertJsonPath('data.management.portal_available', true)
            ->assertJsonPath('data.catalogue.billing_available', false);
        config(['billing.portal_enabled' => false]);
        $this->getJson('/api/v1/me/billing')->assertOk()->assertJsonPath('data.management.portal_available', false);
        Http::assertNothingSent();
    }

    public function test_requires_current_session(): void
    {
        Http::fake();
        $this->enable();
        $this->postJson(self::ENDPOINT)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['auth_version' => 2]), 'web')->withSession(['auth_version' => 1])->postJson(self::ENDPOINT)->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_rejects_all_parameters(): void
    {
        Http::fake();
        $this->mapped();
        foreach (['customer_id', 'user_id', 'subscription_id', 'return_url', 'configuration_id', 'stripe_account', 'mode'] as $field) {
            $this->postJson(self::ENDPOINT, [$field => 'override'])->assertUnprocessable();
        }
        $this->postJson(self::ENDPOINT.'?mode=test')->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_provisioned_customer_still_requires_csrf(): void
    {
        Http::fake();
        $this->provisioned();
        // Exercise the real CSRF middleware rather than Laravel's testing shortcut.
        $this->app['env'] = 'local';
        $this->withSession(['_token' => 'fictional'])->postJson(self::ENDPOINT)->assertStatus(419);
        Http::assertNothingSent();
    }

    public static function blocked(): array
    {
        return [['production'], ['staging'], ['billing.portal_enabled', false, 404], ['billing.portal_configuration', null, 503],
            ['billing.stripe.mode', 'live', 503], ['billing.stripe.test.secret_key', null, 503], ['billing.stripe.test.secret_key', 'sk_live_Test', 503],
            ['billing.stripe.live.secret_key', 'sk_test_Fictional', 503], ['billing.stripe.test.account_id', 'acct_Other', 409],
            ['other'], ['legacy'], ['pending'], ['suspended_at'], ['revoked_at']];
    }

    #[DataProvider('blocked')]
    public function test_local_guards_prevent_network_access(string $case, mixed $value = null, int $status = 409): void
    {
        Http::fake();
        $user = $case === 'legacy' ? $this->mapped() : $this->provisioned();
        if (in_array($case, ['production', 'staging'], true)) {
            $this->app['env'] = $case;
            $this->withSession(['_token' => 'fictional'])->withHeader('X-CSRF-TOKEN', 'fictional');
            $status = 404;
        } elseif ($case === 'other') {
            $this->actingAs(User::factory()->create(), 'web');
        } elseif ($case === 'legacy') {
            DB::table('billing_customers')->insert(['id' => Str::uuid(), 'user_id' => $user->id, 'provider_account_id' => 'acct_Test', 'provider_customer_id' => 'cus_Old']);
        } elseif ($case === 'pending') {
            DB::table('test_checkouts')->update(['customer_id' => null]);
        } elseif (str_ends_with($case, '_at')) {
            DB::table('account_entitlements')->updateOrInsert(['user_id' => $user->id], [$case => now()]);
        } else {
            config([$case => $value]);
        }
        $this->postJson(self::ENDPOINT)->assertStatus($status);
        $this->getJson('/api/v1/me/billing')->assertOk()->assertJsonPath('data.management.portal_available', false);
        Http::assertNothingSent();
    }

    public static function invalidOwnership(): iterable
    {
        yield 'missing mapping' => ['billing_customers', null];
        yield 'foreign mapping owner' => ['billing_customers', 'user_id'];
        yield 'legacy provenance' => ['billing_customers', 'test_webhook_owned', false];
        yield 'mapped account mismatch' => ['billing_customers', 'provider_account_id', 'acct_Other'];
        yield 'mapped customer mismatch' => ['billing_customers', 'provider_customer_id', 'cus_Other'];
        yield 'foreign reservation owner' => ['test_checkouts', 'user_id'];
        yield 'missing reserved session' => ['test_checkouts', 'session_id', null];
        yield 'missing association' => ['stripe_test_checkout_associations', null];
        yield 'foreign association owner' => ['stripe_test_checkout_associations', 'user_id'];
        yield 'association account mismatch' => ['stripe_test_checkout_associations', 'provider_account_id', 'acct_Other'];
        yield 'association customer mismatch' => ['stripe_test_checkout_associations', 'provider_customer_id', 'cus_Other'];
        yield 'association session mismatch' => ['stripe_test_checkout_associations', 'provider_session_id', 'cs_test_Other'];
        yield 'association attempt mismatch' => ['stripe_test_checkout_associations', 'checkout_attempt_id'];
        yield 'reservation price mismatch' => ['test_checkouts', 'price_id', 'price_Other'];
        yield 'subscription price mismatch' => ['billing_subscriptions', 'provider_price_id', 'price_Other'];
        yield 'subscription identity mismatch' => ['billing_subscriptions', 'provider_subscription_id', 'sub_Other'];
        yield 'no verified invoice' => ['billing_periods', 'verified_paid', false];
    }

    #[DataProvider('invalidOwnership')]
    public function test_portal_requires_exact_verified_ownership(string $table, ?string $column, mixed $value = null): void
    {
        Http::fake();
        $owner = $this->provisioned();
        $query = DB::table($table);
        if ($column === null) {
            $query->delete();
        } else {
            $query->update([$column => match ($column) {
                'user_id' => User::factory()->create()->id,
                'checkout_attempt_id' => Str::uuid(),
                default => $value,
            }]);
        }

        $this->postJson(self::ENDPOINT)->assertConflict()->assertJsonMissingPath('url')
            ->assertDontSee($owner->id)->assertDontSee('cus_Own')->assertDontSee('cus_Other');
        $this->getJson('/api/v1/me/billing')->assertOk()->assertJsonPath('data.management.portal_available', false);
        Http::assertNothingSent();
    }

    public function test_portal_rechecks_ownership_after_provider_account_lookup(): void
    {
        $this->provisioned();
        Http::fake(['https://api.stripe.com/v1/account' => function () {
            DB::table('stripe_test_checkout_associations')->delete();

            return Http::response(['object' => 'account', 'id' => 'acct_Test']);
        }]);

        $this->postJson(self::ENDPOINT)->assertConflict()->assertJsonMissingPath('url');
        Http::assertSentCount(1);
    }

    public function test_portal_withholds_the_provider_url_when_ownership_is_revoked_during_session_creation(): void
    {
        $user = $this->provisioned();
        Http::fake([
            'https://api.stripe.com/v1/account' => Http::response(['object' => 'account', 'id' => 'acct_Test']),
            'https://api.stripe.com/v1/customers/cus_Own' => Http::response([
                'object' => 'customer', 'id' => 'cus_Own', 'livemode' => false,
                'metadata' => ['nought_account' => $user->id, 'nought_reservation' => (string) Str::uuid()],
            ]),
            'https://api.stripe.com/v1/billing_portal/sessions' => function (Request $request) use ($user) {
                $this->assertSame('POST', $request->method());
                $this->assertEquals(self::PARAMETERS, $request->data());
                $this->assertSame(1, DB::table('billing_customers')->where('user_id', $user->id)
                    ->where('test_webhook_owned', true)->update(['test_webhook_owned' => false]));

                return Http::response(self::PARAMETERS + [
                    'object' => 'billing_portal.session', 'id' => 'bps_Test', 'livemode' => false, 'url' => self::URL,
                ]);
            },
        ]);

        $this->postJson(self::ENDPOINT)->assertConflict()->assertJsonMissingPath('url')
            ->assertDontSee(self::URL)->assertDontSee('cus_Own');
        Http::assertSentCount(3);
    }

    private function provider(User $user, array $changes = []): void
    {
        $account = ['object' => 'account', 'id' => 'acct_Test'];
        $customer = ['object' => 'customer', 'id' => 'cus_Own', 'livemode' => false, 'metadata' => ['nought_account' => $user->id, 'nought_reservation' => (string) Str::uuid()]];
        $session = self::PARAMETERS + ['object' => 'billing_portal.session', 'id' => 'bps_Test', 'livemode' => false, 'url' => self::URL];
        Http::fake([
            'https://api.stripe.com/v1/account' => Http::response(($changes['account'] ?? []) + $account),
            'https://api.stripe.com/v1/customers/cus_Own' => Http::response(($changes['customer'] ?? []) + $customer),
            'https://api.stripe.com/v1/billing_portal/sessions' => match ($changes['error'] ?? null) {
                'timeout' => fn () => throw new ConnectionException('private detail'),
                'failure' => Http::response('private detail', 500),
                default => Http::response(($changes['session'] ?? []) + $session),
            },
        ]);
    }

    public function test_each_request_creates_a_fresh_session_without_local_changes(): void
    {
        Notification::fake();
        $this->provider($this->provisioned());
        $coverage = DB::table('account_entitlements')->get();
        $slots = DB::table('test_checkouts')->get();
        $billing = [];
        foreach (['billing_customers', 'billing_subscriptions', 'billing_periods', 'stripe_test_checkout_associations'] as $table) {
            $billing[$table] = DB::table($table)->get();
        }
        for ($i = 0; $i < 2; $i++) {
            $response = $this->postJson(self::ENDPOINT)->assertOk()->assertExactJson(['url' => self::URL]);
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
        $this->assertCount(2, Http::recorded(fn (Request $request) => $request->method() === 'POST' && $request->data() == self::PARAMETERS && ! $request->hasHeader('Idempotency-Key')));
        $this->assertEquals($slots, DB::table('test_checkouts')->get());
        $this->assertFalse(config('entitlements.enforcement_enabled'));
        $this->assertEquals($coverage, DB::table('account_entitlements')->get());
        foreach ($billing as $table => $records) {
            $this->assertEquals($records, DB::table($table)->get());
        }
        foreach (['card_retention_selections', 'cards'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Notification::assertNothingSent();
    }

    public static function failures(): iterable
    {
        yield [['account' => ['id' => 'acct_Other']], 1];
        foreach ([['id' => 'cus_Other'], ['livemode' => true], ['deleted' => true], ['metadata' => ['nought_account' => 'other', 'nought_reservation' => (string) Str::uuid()]]] as $override) {
            yield [['customer' => $override], 2];
        }
        foreach ([['customer' => 'cus_Other'], ['id' => null], ['object' => 'other'], ['livemode' => true], ['configuration' => 'bpc_Other'], ['return_url' => 'https://evil.example'], ['url' => self::URL.'?redirect=evil'], ['url' => 'https://billing.stripe.com@evil.example/p/session/test_A'], ['url' => 'https://billing.stripe.com/p/session/live_A']] as $override) {
            yield [['session' => $override], 3];
        }
        yield [['error' => 'failure'], 3];
        yield [['error' => 'timeout'], null];
    }

    #[DataProvider('failures')]
    public function test_provider_failures_are_redacted(array $changes, ?int $count): void
    {
        $this->provider($this->provisioned(), $changes);
        $this->postJson(self::ENDPOINT)->assertStatus(503)->assertDontSee('private detail')->assertDontSee('sk_test_Fictional')->assertDontSee('cus_Own');
        if ($count !== null) {
            Http::assertSentCount($count);
        }
        $this->assertDatabaseHas('test_checkouts', ['customer_id' => 'cus_Own']);
    }
}
