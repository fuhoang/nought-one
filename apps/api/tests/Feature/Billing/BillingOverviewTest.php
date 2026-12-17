<?php

namespace Tests\Feature\Billing;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class BillingOverviewTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/v1/me/billing';

    public function test_guests_and_stale_sessions_receive_non_cacheable_401(): void
    {
        $this->getJson(self::PATH)->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');

        $user = User::factory()->create(['auth_version' => 2]);
        $this->withHeader('Origin', 'http://localhost:3000')
            ->actingAs($user, 'web')->withSession(['auth_version' => 1])
            ->getJson(self::PATH)->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_owner_scope_and_disabled_actions_do_not_reveal_another_accounts_data(): void
    {
        $other = User::factory()->create();
        $this->subscription($other);
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->getJson(self::PATH.'?user_id='.$other->id.'&customer_id=cus_Overview&subscription_id=sub_Overview');

        $catalogue = $this->getJson('/api/v1/billing/plans')->assertOk()->json();
        $response->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['data' => [
            'effective_plan' => 'free', 'enforcement_enabled' => false, 'subscription' => null,
            'reconciliation' => 'none', 'management' => ['portal_available' => false], 'catalogue' => $catalogue,
        ]]);
        $response->assertJsonPath('data.catalogue.billing_available', false)
            ->assertJsonPath('data.catalogue.plans.1.price', null)->assertJsonPath('data.catalogue.plans.2.price', null);
    }

    #[TestWith(['current', 'pro'])]
    #[TestWith(['expired', 'free'])]
    #[TestWith(['suspended_at', 'free'])]
    #[TestWith(['revoked_at', 'free'])]
    public function test_entitlement_is_not_payment_evidence(string $coverage, string $expectedPlan): void
    {
        $this->travelTo(now()->startOfDay());
        $user = User::factory()->create();
        $attributes = [
            'coverage_starts_at' => now()->subDays(20),
            'paid_through_at' => $coverage === 'expired' ? now() : now()->addDays(10),
        ];
        if (str_ends_with($coverage, '_at')) {
            $attributes[$coverage] = now();
        }
        DB::table('account_entitlements')->insert(['user_id' => $user->id] + $attributes);
        Sanctum::actingAs($user);

        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.effective_plan', $expectedPlan)
            ->assertJsonPath('data.enforcement_enabled', false)->assertJsonPath('data.subscription', null);
    }

    public function test_a_checkout_reservation_and_unassociated_receipt_do_not_establish_billing(): void
    {
        $user = User::factory()->create();
        $this->reservation($user);
        $this->receipt();
        Sanctum::actingAs($user);

        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.subscription', null)
            ->assertJsonPath('data.reconciliation', 'none')->assertJsonPath('data.management.portal_available', false);
    }

    public function test_associated_pending_payment_is_neutral_and_get_has_no_side_effects(): void
    {
        $user = User::factory()->create();
        $this->reservation($user, associated: true);
        $this->receipt();
        Sanctum::actingAs($user);
        Http::preventStrayRequests();
        Notification::fake();
        Queue::fake();
        DB::enableQueryLog();

        $response = $this->getJson(self::PATH);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $response->assertOk()->assertJsonPath('data.subscription', null)->assertJsonPath('data.reconciliation', 'pending')
            ->assertJsonPath('data.effective_plan', 'free')->assertDontSee('evt_private')->assertDontSee('private_fact');
        foreach ($queries as $query) {
            $this->assertStringStartsWith('select ', strtolower($query['query']));
        }
        $this->assertDatabaseHas('stripe_test_webhook_events', ['provider_event_id' => 'evt_private', 'outcome' => 'pending', 'processed_at' => null]);
        foreach (['billing_customers', 'billing_subscriptions', 'billing_periods', 'account_entitlements'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Http::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_pending_invoice_cannot_be_attributed_to_two_accounts(): void
    {
        $user = User::factory()->create();
        $this->reservation($user, associated: true);
        $this->receipt();
        $this->subscription(User::factory()->create());
        Sanctum::actingAs($user);

        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.subscription', null)
            ->assertJsonPath('data.reconciliation', 'none');
    }

    public function test_multiple_subscriptions_do_not_produce_an_arbitrary_billing_summary(): void
    {
        $user = User::factory()->create();
        $customer = $this->subscription($user);
        DB::table('billing_subscriptions')->insert([
            'id' => Str::uuid(), 'billing_customer_id' => $customer, 'provider_subscription_id' => 'sub_Ambiguous',
            'provider_price_id' => 'price_Overview', 'status' => 'active', 'lifecycle_event_at' => now(),
        ]);
        Sanctum::actingAs($user);

        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.subscription', null)
            ->assertJsonPath('data.reconciliation', 'unavailable');
    }

    public function test_legacy_fixture_record_does_not_appear_as_stripe_test_payment(): void
    {
        $user = User::factory()->create();
        $this->subscription($user, verified: false);
        Sanctum::actingAs($user);

        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.subscription', null);
    }

    #[TestWith(['incomplete'])]
    #[TestWith(['unpaid'])]
    #[TestWith(['past_due'])]
    public function test_lifecycle_is_not_payment_evidence(string $status): void
    {
        $user = User::factory()->create();
        $this->subscription($user, status: $status);
        Sanctum::actingAs($user);

        $response = $this->getJson(self::PATH)->assertOk();
        $this->assertSame([
            'status' => $status, 'cancel_at_period_end' => false, 'paid_period_starts_at' => null,
            'paid_through_at' => null, 'interval' => null, 'renewal_payment_failed' => false, 'grace_until_at' => null,
        ], $response->json('data.subscription'));
    }

    private function reservation(User $user, bool $associated = false): void
    {
        $attempt = Str::uuid();
        DB::table('test_checkouts')->insert([
            'user_id' => $user->id, 'stripe_account' => 'acct_Overview', 'customer_id' => 'cus_Overview',
            'price_id' => 'price_Overview', 'attempt_id' => $attempt, 'session_id' => 'cs_test_Overview', 'expires_at' => now()->addHour()->timestamp,
        ]);
        if ($associated) {
            DB::table('stripe_test_checkout_associations')->insert([
                'user_id' => $user->id, 'provider_account_id' => 'acct_Overview', 'provider_customer_id' => 'cus_Overview',
                'provider_price_id' => 'price_Overview', 'provider_subscription_id' => 'sub_Overview',
                'provider_session_id' => 'cs_test_Overview', 'checkout_attempt_id' => $attempt,
            ]);
        }
    }

    private function receipt(): void
    {
        DB::table('stripe_test_webhook_events')->insert([
            'provider_account_id' => 'acct_Overview', 'provider_event_id' => 'evt_private',
            'fingerprint' => str_repeat('a', 64), 'received_at' => now(), 'outcome' => 'pending',
            'facts' => json_encode([
                'type' => 'invoice.paid', 'customer' => 'cus_Overview', 'subscription' => 'sub_Overview',
                'price' => 'price_Overview', 'invoice' => 'in_Private', 'private_fact' => 'not public',
            ], JSON_THROW_ON_ERROR),
        ]);
    }

    private function subscription(User $user, bool $verified = true, string $status = 'active'): string
    {
        $customer = (string) Str::uuid();
        DB::table('billing_customers')->insert([
            'id' => $customer, 'user_id' => $user->id, 'provider_account_id' => 'acct_Overview',
            'provider_customer_id' => 'cus_Overview', 'test_webhook_owned' => $verified,
        ]);
        DB::table('billing_subscriptions')->insert([
            'id' => Str::uuid(), 'billing_customer_id' => $customer, 'provider_subscription_id' => 'sub_Overview',
            'provider_price_id' => 'price_Overview', 'status' => $status, 'lifecycle_event_at' => now(),
        ]);

        return $customer;
    }
}
