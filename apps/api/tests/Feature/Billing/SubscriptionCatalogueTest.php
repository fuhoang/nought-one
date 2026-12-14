<?php

namespace Tests\Feature\Billing;

use App\Models\Card;
use App\Models\User;
use App\Services\Billing\CheckoutPreflight;
use App\Services\Billing\SubscriptionCatalogue;
use App\Services\Entitlements;
use App\Support\PlanId;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class SubscriptionCatalogueTest extends TestCase
{
    use RefreshDatabase;

    private const SELECTION = ['plan_id' => 'pro', 'interval' => 'month'];

    public function test_public_catalogue_defaults_to_unpriced_and_matches_entitlement_allowances(): void
    {
        Http::fake();
        $response = $this->getJson('/api/v1/billing/plans?price_id=price_untrusted&currency=USD')
            ->assertOk()->assertJsonPath('billing_available', false)->assertJsonCount(3, 'plans');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        foreach ([[PlanId::Free, null], [PlanId::Pro, 'month'], [PlanId::Pro, 'year']] as $index => [$plan, $interval]) {
            $limits = app(Entitlements::class)->limitsAndCatalogue($plan);
            $response->assertJsonPath("plans.$index", [
                'plan_id' => $plan->value,
                'interval' => $interval,
                'price' => null,
                'features' => [
                    'cards_total' => $limits['creation_limit'],
                    'cards_non_archived' => $limits['non_archived_limit'],
                    'templates' => $limits['templates'],
                    'analytics_days' => $limits['analytics_days'],
                ],
            ]);
        }
        $this->assertNull(app(SubscriptionCatalogue::class)->validatedStripeConfiguration());
        $this->postJson('/api/v1/billing/checkout', self::SELECTION)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_only_approved_live_display_prices_are_public_and_checkout_remains_unavailable(): void
    {
        $this->configureStripe('test');
        $this->getJson('/api/v1/billing/plans')->assertOk()->assertJsonPath('plans.1.price', null);
        $this->configureStripe('live');
        config(['billing.fixture_secret' => 'fixture-secret-private', 'billing.fixture_account' => 'fixture-account-private']);
        $response = $this->getJson('/api/v1/billing/plans')
            ->assertOk()
            ->assertJsonPath('billing_available', false)
            ->assertJsonPath('plans.0.price', null)
            ->assertJsonPath('plans.1.price', ['amount_minor' => 123, 'currency' => 'GBP'])
            ->assertJsonPath('plans.2.price', ['amount_minor' => 456, 'currency' => 'GBP']);
        foreach (['sk_live_Fictional', 'whsec_testFictional', 'whsec_liveFictional', 'acct_Fictional', 'price_liveMonth', 'price_liveYear', 'fixture-secret-private', 'fixture-account-private'] as $private) {
            $this->assertStringNotContainsString($private, $response->getContent());
        }
    }

    #[DataProvider('stripeModes')]
    public function test_webhook_signing_secrets_must_be_isolated_in_either_mode(string $mode): void
    {
        $this->configureStripe('test');
        $this->configureStripe('live');
        config(['billing.stripe.mode' => $mode]);
        $catalogue = app(SubscriptionCatalogue::class);

        $this->assertSame($mode, $catalogue->validatedStripeConfiguration()['mode'] ?? null);

        config(['billing.stripe.live.webhook_secret' => config('billing.stripe.test.webhook_secret')]);
        $this->assertNull($catalogue->validatedStripeConfiguration());
        $this->getJson('/api/v1/billing/plans')->assertOk()
            ->assertJsonPath('billing_available', false)
            ->assertJsonPath('plans.1.price', null)
            ->assertJsonPath('plans.2.price', null);
    }

    public static function stripeModes(): array
    {
        return ['test mode' => ['test'], 'live mode' => ['live']];
    }

    #[DataProvider('invalidSettings')]
    public function test_invalid_or_incomplete_stripe_configuration_is_rejected(string $key, mixed $value): void
    {
        $this->configureStripe('live');
        config(['billing.stripe.'.$key => $value]);

        $this->assertNull(app(SubscriptionCatalogue::class)->validatedStripeConfiguration());
        $this->getJson('/api/v1/billing/plans')->assertOk()
            ->assertJsonPath('plans.1.price', null)
            ->assertJsonPath('plans.2.price', null);
    }

    public static function invalidSettings(): array
    {
        return [
            'disabled' => ['enabled', false],
            'unknown mode' => ['mode', 'other'],
            'missing account' => ['live.account_id', null],
            'wrong mode key' => ['live.secret_key', 'sk_test_Fictional'],
            'missing webhook secret' => ['live.webhook_secret', null],
            'malformed webhook secret' => ['live.webhook_secret', 'whsec_'],
            'unsupported currency' => ['live.currency', 'ZZZ'],
            'unapproved price' => ['live.approved_pro_prices.year', null],
            'bad identifier' => ['live.approved_pro_prices.month.price_id', 'prod_NotAPrice'],
            'duplicate ID' => ['live.approved_pro_prices.year.price_id', 'price_liveMonth'],
            'cross-mode ID' => ['test.approved_pro_prices.month.price_id', 'price_liveMonth'],
            'nonpositive amount' => ['live.approved_pro_prices.month.amount_minor', 0],
        ];
    }

    public function test_preflight_rejects_untrusted_selection_and_requires_an_authenticated_owner(): void
    {
        $actor = User::factory()->create();
        $this->assertPreflightRejected(401, null, self::SELECTION);
        $this->assertPreflightRejected(503, $actor, self::SELECTION);

        $this->configureStripe('test');
        foreach ([
            ['plan_id' => 'free', 'interval' => 'month'],
            ['plan_id' => 'pro', 'interval' => 'week'],
            self::SELECTION + ['price_id' => 'price_untrusted'],
            self::SELECTION + ['currency' => 'USD'],
            self::SELECTION + ['amount_minor' => 1],
            self::SELECTION + ['account_id' => (string) Str::uuid()],
            self::SELECTION + ['entitlement' => 'pro'],
        ] as $selection) {
            $this->assertPreflightRejected(422, $actor, $selection);
        }
    }

    public function test_preflight_is_account_scoped_and_leaves_billing_cards_retention_and_entitlements_unchanged(): void
    {
        $owner = User::factory()->create();
        $subscriber = User::factory()->create();
        $card = Card::factory()->for($owner)->create();
        DB::table('card_retention_selections')->insert(['user_id' => $owner->id, 'card_id' => $card->id, 'slot' => 1]);
        DB::table('account_entitlements')->insert(['user_id' => $owner->id]);
        $customerId = (string) Str::uuid();
        DB::table('billing_customers')->insert([
            'id' => $customerId, 'user_id' => $subscriber->id,
            'provider_account_id' => 'acct_Fictional', 'provider_customer_id' => 'cus_Fictional',
        ]);
        DB::table('billing_subscriptions')->insert([
            'id' => (string) Str::uuid(), 'billing_customer_id' => $customerId,
            'provider_subscription_id' => 'sub_Fictional', 'provider_price_id' => 'price_testMonth', 'status' => 'active',
        ]);

        $this->configureStripe('test');
        Http::fake();
        Queue::fake();
        $tables = ['billing_customers', 'billing_subscriptions', 'billing_events', 'billing_periods', 'cards', 'card_retention_selections', 'account_entitlements'];
        $before = array_map(fn (string $table): array => DB::table($table)->get()->all(), $tables);
        $at = CarbonImmutable::parse('2030-01-01T00:00:00Z');
        $result = app(CheckoutPreflight::class)->prepare($owner, self::SELECTION, $at);

        $this->assertSame([
            'account_id' => $owner->id, 'mode' => 'test', 'provider_account_id' => 'acct_Fictional',
            'plan_id' => 'pro', 'interval' => 'month', 'price_id' => 'price_testMonth',
        ], $result);
        $this->assertPreflightRejected(409, $subscriber, self::SELECTION);
        $this->assertEquals($before, array_map(fn (string $table): array => DB::table($table)->get()->all(), $tables));
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    private function assertPreflightRejected(int $status, ?User $actor, array $selection): void
    {
        try {
            app(CheckoutPreflight::class)->prepare($actor, $selection, CarbonImmutable::parse('2030-01-01T00:00:00Z'));
            $this->fail('Expected Checkout preflight to reject the request.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }

    private function configureStripe(string $mode): void
    {
        config([
            'billing.stripe.enabled' => true,
            'billing.stripe.mode' => $mode,
            'billing.stripe.'.$mode => [
                'account_id' => 'acct_Fictional',
                'secret_key' => 'sk_'.$mode.'_Fictional',
                'webhook_secret' => 'whsec_'.$mode.'Fictional',
                'currency' => 'GBP',
                'approved_pro_prices' => [
                    'month' => ['price_id' => 'price_'.$mode.'Month', 'amount_minor' => 123],
                    'year' => ['price_id' => 'price_'.$mode.'Year', 'amount_minor' => 456],
                ],
            ],
        ]);
    }
}
