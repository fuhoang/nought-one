<?php

namespace Tests\Feature\Billing;

use App\Http\Requests\RawStripeWebhookRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class StripeTestWebhookTest extends TestCase
{
    use DatabaseMigrations;

    private const PATH = '/api/v1/billing/stripe/webhook';

    private const SECRET = 'whsec_fictional_local_webhook_test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-16T12:00:00Z'));
        Http::fake();
        Notification::fake();
    }

    protected function tearDown(): void
    {
        // Only the isolated test database may discard webhook evidence.
        DB::table('stripe_test_checkout_associations')->delete();
        DB::table('stripe_test_webhook_events')->delete();
        DB::table('billing_customers')->where('test_webhook_owned', true)->delete();
        parent::tearDown();
    }

    public function test_http_capture_keeps_only_the_webhook_json_opaque(): void
    {
        $body = '{"unexpected":"must not enter the input bag"}';
        $server = ['CONTENT_TYPE' => 'application/json'];
        $request = RawStripeWebhookRequest::createFromBase(SymfonyRequest::create(self::PATH, 'POST', server: $server, content: $body));
        $this->assertSame([], $request->json()->all());
        $this->assertSame($body, $request->getContent());
        $ordinary = RawStripeWebhookRequest::createFromBase(SymfonyRequest::create('/api/v1/billing/checkout', 'POST', server: $server, content: $body));
        $this->assertSame('must not enter the input bag', $ordinary->json('unexpected'));
    }

    public function test_route_is_not_registered_by_default_or_in_production(): void
    {
        $this->postJson(self::PATH)->assertNotFound();
        $this->app->instance('env', 'production');
        try {
            $this->enable();
            $this->postJson(self::PATH)->assertNotFound();
        } finally {
            $this->app->instance('env', 'testing');
        }
        $this->enable();
        $this->app->instance('env', 'staging');
        try {
            $this->postJson(self::PATH)->assertNotFound();
        } finally {
            $this->app->instance('env', 'testing');
        }
    }

    #[TestWith(['missing', 400])]
    #[TestWith(['wrong', 400])]
    #[TestWith(['expired', 400])]
    #[TestWith(['future', 400])]
    #[TestWith(['altered', 400])]
    #[TestWith(['malformed', 400])]
    #[TestWith(['large_header', 413])]
    #[TestWith(['large_body', 413])]
    #[TestWith(['invalid_json', 422])]
    #[TestWith(['version', 422])]
    #[TestWith(['account', 422])]
    #[TestWith(['live', 422])]
    #[TestWith(['secret_missing', 503])]
    #[TestWith(['live_secret', 503])]
    public function test_untrusted_deliveries_never_enter_the_inbox(string $scenario, int $status): void
    {
        $this->enable();
        $event = $this->invoice();
        $time = now()->timestamp;
        $event = match ($scenario) {
            'version' => array_replace($event, ['api_version' => '2024-06-20']),
            'account' => array_replace($event, ['account' => 'acct_other']),
            'live' => array_replace($event, ['livemode' => true]),
            default => $event,
        };
        $body = match ($scenario) {
            'large_body' => str_repeat('a', 262145),
            'invalid_json' => '{',
            default => json_encode($event, JSON_THROW_ON_ERROR),
        };
        $header = match ($scenario) {
            'missing' => '',
            'wrong' => $this->signature('not the payload', $time),
            'expired' => $this->signature($body, $time - 301),
            'future' => $this->signature($body, $time + 301),
            'malformed' => $this->signature($body, $time).',t='.$time,
            'large_header' => str_repeat('a', 4097),
            default => $this->signature($body, $time),
        };
        if ($scenario === 'secret_missing') {
            config(['billing.stripe.test.webhook_secret' => null]);
        }
        if ($scenario === 'live_secret') {
            config(['billing.stripe.live.webhook_secret' => self::SECRET]);
        }

        $response = $this->requestBody($body.($scenario === 'altered' ? ' ' : ''), $header);
        $response->assertStatus($status)->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame('', $response->getContent());
        $this->assertDatabaseCount('stripe_test_webhook_events', 0);
        $this->assertDatabaseCount('billing_periods', 0);
    }

    #[TestWith(['month', 30])]
    #[TestWith(['year', 365])]
    public function test_paid_periods_renew_without_double_credit(string $interval, int $days): void
    {
        $this->enable();
        $owner = $this->checkout($interval);
        $completion = $this->completion($owner);
        if ($interval === 'year') {
            $completion['data']['object']['line_items'] = [
                'object' => 'list', 'has_more' => false,
                'data' => [['quantity' => 1, 'price' => $this->price('year')]],
            ];
        }
        $this->deliver($completion)->assertNoContent();
        $this->deliver($completion)->assertNoContent();
        $this->deliver(array_replace($completion, ['id' => 'evt_completionAgain']))->assertNoContent();
        $this->assertDatabaseCount('stripe_test_checkout_associations', 1);
        $this->assertDatabaseCount('billing_subscriptions', 0);
        $this->assertNull($owner->accountEntitlement()->first());
        $start = now()->subDay()->timestamp;
        $end = $start + $days * 86400;
        $first = $this->invoice(start: $start, interval: $interval);
        $this->deliver($first)->assertNoContent();
        $this->deliver($first)->assertNoContent();
        $duplicate = array_replace($first, ['id' => 'evt_duplicate', 'type' => 'invoice.payment_succeeded']);
        $this->deliver($duplicate)->assertNoContent();
        $this->assertDatabaseCount('billing_periods', 1);
        $this->assertSame($end, $owner->accountEntitlement()->firstOrFail()->paid_through_at->timestamp);
        $this->actingAs($owner, 'web')->getJson('/api/v1/me/billing')->assertOk()
            ->assertJsonPath('data.effective_plan', 'pro')
            ->assertJsonPath('data.subscription.status', null)
            ->assertJsonPath('data.subscription.interval', $interval)
            ->assertJsonPath('data.subscription.paid_through_at', CarbonImmutable::createFromTimestampUTC($end)->toISOString());

        $this->travelTo(CarbonImmutable::createFromTimestampUTC($end));
        $renewal = $this->invoice('renewal', $end, $interval);
        $this->deliver($renewal)->assertNoContent();
        $this->assertDatabaseCount('billing_periods', 2);
        $this->assertSame($end + $days * 86400, $owner->accountEntitlement()->firstOrFail()->paid_through_at->timestamp);
        $this->getJson('/api/v1/me/billing')->assertOk()
            ->assertJsonPath('data.subscription.paid_through_at', CarbonImmutable::createFromTimestampUTC($end + $days * 86400)->toISOString())
            ->assertJsonMissingPath('data.subscription.renews_at');
        $this->assertDatabaseCount('billing_events', 0);
        Http::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_pending_delivery_survives_provisioning_and_conflicting_retries(): void
    {
        $this->enable();
        $first = $this->invoice();
        $this->deliver($first)->assertServiceUnavailable();
        $this->assertDatabaseHas('stripe_test_webhook_events', ['provider_event_id' => 'evt_first', 'outcome' => 'pending']);
        $owner = $this->checkout(session: null);
        $this->deliver($first)->assertServiceUnavailable();
        $this->assertDatabaseCount('billing_periods', 0);

        $completion = $this->completion($owner);
        $this->deliver($completion)->assertServiceUnavailable();
        DB::table('test_checkouts')->where('user_id', $owner->id)->update(['session_id' => 'cs_test_ready']);
        $this->deliver($first)->assertServiceUnavailable();
        $this->assertNull($owner->accountEntitlement()->first());
        $body = json_encode($first, JSON_THROW_ON_ERROR);
        $this->requestBody($body.' ', $this->signature($body.' ', now()->timestamp))->assertConflict();
        $this->travelTo(now()->addHour());
        $this->artisan('billing:replay-test-webhook', ['event' => 'evt_completion'])->expectsOutput('applied')->assertSuccessful();
        $this->assertNull($owner->accountEntitlement()->first());
        $this->artisan('billing:replay-test-webhook', ['event' => 'evt_first'])->expectsOutput('applied')->assertSuccessful();
        $this->deliver($first)->assertNoContent();
        $this->assertDatabaseHas('stripe_test_webhook_events', ['provider_event_id' => 'evt_first', 'outcome' => 'applied']);
        $this->assertDatabaseCount('billing_periods', 1);
    }

    public function test_cross_account_and_legacy_mappings_cannot_grant_coverage(): void
    {
        $this->enable();
        $owner = $this->checkout(account: 'acct_other');
        $completion = $this->completion($owner);
        $this->deliver($completion)->assertConflict();
        $this->deliver($this->invoice())->assertServiceUnavailable();
        DB::table('test_checkouts')->update(['stripe_account' => 'acct_webhook']);
        DB::table('billing_customers')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $owner->id,
            'provider_account_id' => 'acct_webhook', 'provider_customer_id' => 'cus_owner',
        ]);
        $this->deliver($this->invoice())->assertConflict();
        $this->deliver($completion)->assertConflict();
        $this->assertDatabaseCount('billing_subscriptions', 0);
        $this->assertNull($owner->accountEntitlement()->first());
    }

    public function test_subscription_cannot_be_claimed_by_another_checkout_customer(): void
    {
        $this->enable();
        $owner = $this->checkout();
        $this->deliver($this->completion($owner))->assertNoContent();
        $this->deliver($this->invoice())->assertNoContent();
        $other = $this->checkout(session: 'cs_test_other', customer: 'cus_other');
        $this->deliver($this->completion($other, 'claimCompletion'))->assertConflict();
        $claim = $this->invoice('claim');
        $claim['data']['object']['customer'] = 'cus_other';
        $this->deliver($claim)->assertConflict();
        $this->assertDatabaseCount('billing_customers', 1);
        $this->assertDatabaseCount('billing_periods', 1);
        $this->assertNull($other->accountEntitlement()->first());
    }

    public function test_checkout_customer_uniqueness_is_enforced_in_postgresql(): void
    {
        $this->checkout();
        $other = User::factory()->create();
        $inserted = DB::table('test_checkouts')->insertOrIgnore([
            'user_id' => $other->id, 'stripe_account' => 'acct_other', 'customer_id' => 'cus_owner',
            'attempt_id' => (string) Str::uuid(), 'price_id' => 'price_month', 'expires_at' => now()->timestamp,
        ]);
        $this->assertSame(0, $inserted);
        $this->assertDatabaseCount('test_checkouts', 1);
    }

    #[TestWith(['wrong_account', 422])]
    #[TestWith(['wrong_customer', 409])]
    #[TestWith(['wrong_session', 409])]
    #[TestWith(['wrong_attempt', 409])]
    #[TestWith(['wrong_price', 409])]
    #[TestWith(['missing_reservation', 503])]
    #[TestWith(['live_object', 422])]
    #[TestWith(['invalid_subscription', 422])]
    #[TestWith(['wrong_mode', 422])]
    #[TestWith(['incomplete_session', 422])]
    #[TestWith(['forged_redirect', 400])]
    public function test_checkout_completion_requires_exact_signed_reservation_evidence(string $case, int $status): void
    {
        $this->enable();
        $owner = $this->checkout();
        $completion = $this->completion($owner);
        $session = &$completion['data']['object'];
        match ($case) {
            'wrong_account' => $completion['account'] = 'acct_other',
            'wrong_customer' => $session['customer'] = 'cus_other',
            'wrong_session' => $session['id'] = 'cs_test_unrelated',
            'wrong_attempt' => $session['client_reference_id'] = (string) Str::uuid(),
            'wrong_price' => $session['line_items'] = [
                'object' => 'list', 'has_more' => false,
                'data' => [['quantity' => 1, 'price' => $this->price('year')]],
            ],
            'missing_reservation' => DB::table('test_checkouts')->where('user_id', $owner->id)->delete(),
            'live_object' => $session['livemode'] = true,
            'invalid_subscription' => $session['subscription'] = null,
            'wrong_mode' => $session['mode'] = 'payment',
            'incomplete_session' => $session['status'] = 'open',
            default => null,
        };
        if ($case === 'forged_redirect') {
            $this->postJson(self::PATH.'?session_id=cs_test_ready', $completion)->assertStatus($status);
        } else {
            $this->deliver($completion)->assertStatus($status);
        }
        $this->assertDatabaseCount('stripe_test_checkout_associations', 0);
        $this->assertDatabaseCount('billing_subscriptions', 0);
        $this->assertNull($owner->accountEntitlement()->first());
    }

    public function test_a_session_cannot_be_reassigned_to_an_unrelated_paid_subscription(): void
    {
        $this->enable();
        $owner = $this->checkout();
        $this->deliver($this->completion($owner))->assertNoContent();
        $this->deliver($this->completion($owner, 'conflict', subscription: 'sub_unrelated'))->assertConflict();
        $unrelated = $this->invoice();
        $unrelated['data']['object']['subscription'] = 'sub_unrelated';
        $unrelated['data']['object']['lines']['data'][0]['subscription'] = 'sub_unrelated';
        $this->deliver($unrelated)->assertServiceUnavailable();
        $this->artisan('billing:replay-test-webhook', ['event' => 'evt_first'])->expectsOutput('pending')->assertFailed();
        $this->assertDatabaseCount('stripe_test_checkout_associations', 1);
        $this->assertDatabaseHas('stripe_test_checkout_associations', [
            'provider_session_id' => 'cs_test_ready', 'provider_subscription_id' => 'sub_owner',
        ]);
        $this->assertDatabaseCount('billing_periods', 0);
        $this->assertNull($owner->accountEntitlement()->first());
    }

    public function test_completion_rolls_back_when_its_receipt_cannot_be_marked_applied(): void
    {
        $this->enable();
        $owner = $this->checkout();
        DB::statement("ALTER TABLE stripe_test_webhook_events ADD CONSTRAINT simulated_outcome_failure CHECK (outcome <> 'applied') NOT VALID");
        try {
            $this->deliver($this->completion($owner))->assertServiceUnavailable();
            $this->assertDatabaseCount('stripe_test_checkout_associations', 0);
            $this->assertDatabaseHas('stripe_test_webhook_events', ['provider_event_id' => 'evt_completion', 'outcome' => 'pending']);
        } finally {
            DB::statement('ALTER TABLE stripe_test_webhook_events DROP CONSTRAINT simulated_outcome_failure');
        }
        $this->artisan('billing:replay-test-webhook', ['event' => 'evt_completion'])->expectsOutput('applied')->assertSuccessful();
        $this->assertDatabaseCount('stripe_test_checkout_associations', 1);
        $this->assertNull($owner->accountEntitlement()->first());
    }

    public function test_unpaid_lifecycle_cannot_provision_and_cancellation_preserves_paid_coverage(): void
    {
        $this->enable();
        $owner = $this->checkout();
        $created = $this->lifecycle('created', 'incomplete', now()->timestamp - 90);
        $created['type'] = 'customer.subscription.created';
        $this->deliver($created)->assertServiceUnavailable();
        $unpaid = $this->lifecycle('unpaid', 'unpaid', now()->timestamp - 60);
        $this->deliver($unpaid)->assertServiceUnavailable();
        $this->assertNull($owner->accountEntitlement()->first());

        $this->deliver($this->completion($owner))->assertNoContent();
        $this->deliver($this->invoice())->assertNoContent();
        $end = $owner->accountEntitlement()->firstOrFail()->paid_through_at->timestamp;
        $this->deliver($this->invoice('failed', $end, paid: false))->assertNoContent();
        $scheduled = $this->lifecycle('scheduled', 'active', now()->timestamp - 10, true);
        $this->deliver($scheduled)->assertNoContent();
        $this->assertDatabaseHas('billing_subscriptions', ['status' => 'active', 'cancel_at_period_end' => true]);
        $this->actingAs($owner, 'web')->getJson('/api/v1/me/billing')->assertOk()
            ->assertJsonPath('data.subscription.status', 'active')
            ->assertJsonPath('data.subscription.cancel_at_period_end', true)
            ->assertJsonPath('data.subscription.renewal_payment_failed', true)
            ->assertJsonPath('data.subscription.grace_until_at', null);
        $this->deliver($this->lifecycle('deleted', 'canceled', now()->timestamp))->assertNoContent();
        $this->deliver($unpaid)->assertNoContent();
        $this->assertDatabaseHas('stripe_test_webhook_events', ['provider_event_id' => 'evt_unpaid', 'outcome' => 'stale']);
        $this->assertDatabaseHas('billing_subscriptions', ['status' => 'canceled']);
        $coverage = $owner->accountEntitlement()->firstOrFail();
        $this->assertSame($end, $coverage->paid_through_at->timestamp);
        $this->assertSame($end + 7 * 86400, $coverage->grace_until_at->timestamp);
        $this->getJson('/api/v1/me/billing')->assertOk()
            ->assertJsonPath('data.subscription.status', 'canceled')
            ->assertJsonPath('data.subscription.cancel_at_period_end', false)
            ->assertJsonPath('data.subscription.paid_through_at', CarbonImmutable::createFromTimestampUTC($end)->toISOString());
        $this->travelTo(CarbonImmutable::createFromTimestampUTC($end));
        $this->getJson('/api/v1/me/billing')->assertOk()
            ->assertJsonPath('data.effective_plan', 'pro')
            ->assertJsonPath('data.subscription.grace_until_at', CarbonImmutable::createFromTimestampUTC($end + 7 * 86400)->toISOString());
        $this->travel(7)->days();
        $this->getJson('/api/v1/me/billing')->assertOk()
            ->assertJsonPath('data.effective_plan', 'free')
            ->assertJsonPath('data.subscription.grace_until_at', null)
            ->assertJsonPath('data.subscription.paid_through_at', CarbonImmutable::createFromTimestampUTC($end)->toISOString());
    }

    public function test_conflicting_invoice_rolls_back_provisioning(): void
    {
        $this->enable();
        $owner = $this->checkout();
        $this->deliver($this->completion($owner))->assertNoContent();
        $this->deliver($this->invoice())->assertNoContent();
        $otherOwner = $this->checkout(session: 'cs_test_other', customer: 'cus_other');
        $this->deliver($this->completion($otherOwner, 'otherCompletion', subscription: 'sub_other'))->assertNoContent();
        $other = $this->invoice();
        $other['id'] = 'evt_other';
        $other['data']['object']['customer'] = 'cus_other';
        $other['data']['object']['subscription'] = 'sub_other';
        $other['data']['object']['lines']['data'][0]['subscription'] = 'sub_other';
        $this->deliver($other)->assertConflict();
        $this->assertDatabaseCount('billing_subscriptions', 1);
        $this->assertDatabaseCount('billing_periods', 1);
        $this->assertDatabaseHas('stripe_test_webhook_events', ['provider_event_id' => 'evt_other', 'outcome' => 'pending']);
    }

    public function test_database_write_failure_leaves_replayable_evidence(): void
    {
        $this->enable();
        $owner = $this->checkout();
        $this->deliver($this->completion($owner))->assertNoContent();
        DB::statement('ALTER TABLE billing_periods ADD CONSTRAINT simulated_write_failure CHECK (false) NOT VALID');
        try {
            $this->deliver($this->invoice())->assertServiceUnavailable();
            $this->assertDatabaseCount('billing_customers', 0);
            $this->assertDatabaseCount('billing_subscriptions', 0);
            $this->assertDatabaseCount('account_entitlements', 0);
            $this->assertDatabaseHas('stripe_test_webhook_events', ['provider_event_id' => 'evt_first', 'outcome' => 'pending']);
        } finally {
            DB::statement('ALTER TABLE billing_periods DROP CONSTRAINT simulated_write_failure');
        }
        $this->deliver($this->invoice())->assertNoContent();
        $this->assertDatabaseCount('billing_periods', 1);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_concurrent_delivery_and_replay_wait_for_owner_then_apply_once(bool $concurrentCompletion): void
    {
        $this->enable();
        $owner = $this->checkout();
        $event = $this->invoice();
        $this->deliver($event)->assertServiceUnavailable();
        $completion = $this->completion($owner);
        if (! $concurrentCompletion) {
            $this->deliver($completion)->assertNoContent();
        }
        $deliveries = $concurrentCompletion
            ? ['completion' => $completion, 'duplicate-completion' => $completion, 'delivery' => $event]
            : ['delivery' => $event, 'replay' => $event];

        $workers = [];
        DB::beginTransaction();
        try {
            User::query()->lockForUpdate()->findOrFail($owner->id);
            foreach ($deliveries as $kind => $delivery) {
                $name = 'test-webhook-'.$kind.'-'.Str::random(12);
                $worker = $this->worker($name, $kind, $delivery);
                $workers[$kind] = $worker;
                $deadline = hrtime(true) + 10_000_000_000;
                do {
                    DB::selectOne('select pg_stat_clear_snapshot()');
                    $waiting = DB::selectOne("select 1 from pg_stat_activity where application_name = ? and wait_event_type = 'Lock' and query ilike '%users%for update%'", [$name]);
                    if ($waiting !== null) {
                        break;
                    }
                    usleep(20_000);
                } while ($worker->isRunning() && hrtime(true) < $deadline);
                $this->assertNotNull($waiting, $worker->getErrorOutput());
            }
            $this->assertDatabaseCount('billing_periods', 0);
            DB::commit();
            foreach ($workers as $kind => $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
                if ($kind === 'delivery' && $concurrentCompletion) {
                    $this->assertContains($worker->getOutput(), ['applied', 'pending']);
                } else {
                    $this->assertSame('applied', $worker->getOutput());
                }
            }
            $this->deliver($event)->assertNoContent();
            $this->assertDatabaseCount('stripe_test_webhook_events', 2);
            $this->assertDatabaseCount('stripe_test_checkout_associations', 1);
            $this->assertDatabaseCount('billing_periods', 1);
            $this->assertDatabaseCount('account_entitlements', 1);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($workers as $worker) {
                $worker->stop(0);
            }
        }
    }

    private function worker(string $name, string $kind, array $event): Process
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $worker = new Process([PHP_BINARY, '-r', <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $db = $app['db']->connection();
            if (! $app->environment('testing') || $db->getDriverName() !== 'pgsql' || $db->getDatabaseName() !== 'nought_one_test') {
                throw new RuntimeException('Webhook workers require isolated PostgreSQL.');
            }
            $db->selectOne("select set_config('application_name', ?, false)", [$argv[1]]);
            $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            Carbon\CarbonImmutable::setTestNow(Carbon\CarbonImmutable::createFromTimestampUTC($input['time']));
            $verifier = $app->make(App\Services\Billing\StripeTestWebhookVerifier::class);
            $billing = $app->make(App\Services\Billing\BillingReconciliation::class);
            if ($argv[2] === 'replay') {
                echo $billing->replayTestWebhook('evt_first', $verifier);
            } else {
                $event = $verifier->verify($input['body'], $input['header']);
                $fact = $app->make(App\Services\Billing\StripeTestWebhookFacts::class)->normalize($event);
                echo $billing->reconcileTestWebhook($fact, hash('sha256', $input['body']));
            }
            PHP, '--', $name, $kind], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '', 'DB_DATABASE' => 'nought_one_test',
            'BILLING_STRIPE_TEST_WEBHOOKS_ENABLED' => 'true', 'BILLING_STRIPE_MODE' => 'test',
            'BILLING_STRIPE_TEST_ACCOUNT_ID' => 'acct_webhook', 'BILLING_STRIPE_TEST_WEBHOOK_SECRET' => self::SECRET,
            'BILLING_STRIPE_TEST_CURRENCY' => 'gbp', 'BILLING_STRIPE_TEST_MONTH_PRICE' => 'price_month',
            'BILLING_STRIPE_TEST_MONTH_AMOUNT' => '900',
        ], json_encode(['body' => $body, 'time' => now()->timestamp, 'header' => $this->signature($body, now()->timestamp)], JSON_THROW_ON_ERROR), 30);
        $worker->start();

        return $worker;
    }

    #[TestWith(['checkout.session.completed'])]
    #[TestWith(['price'])]
    #[TestWith(['partial'])]
    #[TestWith(['out_of_band'])]
    #[TestWith(['proration'])]
    public function test_insufficient_settlement_evidence_cannot_grant_coverage(string $scenario): void
    {
        $this->enable();
        $this->checkout();
        $event = $this->invoice();
        $invoice = &$event['data']['object'];
        match ($scenario) {
            'checkout.session.completed' => $event['type'] = $scenario,
            'price' => $invoice['lines']['data'][0]['price']['id'] = 'price_other',
            'partial' => $invoice['amount_paid'] = 1,
            'out_of_band' => $invoice['paid_out_of_band'] = true,
            'proration' => $invoice['lines']['data'][0]['proration'] = true,
        };
        $this->deliver($event)->assertUnprocessable();
        $this->assertDatabaseCount('billing_periods', 0);
        $this->assertDatabaseCount('account_entitlements', 0);
    }

    private function enable(): void
    {
        config([
            'billing.test_webhooks_enabled' => true,
            'billing.stripe.mode' => 'test',
            'billing.stripe.test.account_id' => 'acct_webhook',
            'billing.stripe.test.webhook_secret' => self::SECRET,
            'billing.stripe.test.currency' => 'gbp',
            'billing.stripe.test.approved_pro_prices.month' => ['price_id' => 'price_month', 'amount_minor' => 900],
            'billing.stripe.test.approved_pro_prices.year' => ['price_id' => 'price_year', 'amount_minor' => 9000],
        ]);
        Route::prefix('api')->middleware('api')->group(base_path('routes/api.php'));
    }

    private function checkout(string $interval = 'month', string $account = 'acct_webhook', ?string $session = 'cs_test_ready', string $customer = 'cus_owner'): User
    {
        $owner = User::factory()->create();
        DB::table('test_checkouts')->insert([
            'user_id' => $owner->id, 'stripe_account' => $account, 'customer_id' => $customer,
            'attempt_id' => (string) Str::uuid(), 'price_id' => 'price_'.$interval,
            'session_id' => $session, 'expires_at' => now()->addHour()->timestamp,
        ]);

        return $owner;
    }

    private function completion(User $owner, string $name = 'completion', string $subscription = 'sub_owner'): array
    {
        $checkout = DB::table('test_checkouts')->where('user_id', $owner->id)->first();

        return $this->event($name, 'checkout.session.completed', now()->timestamp, [
            'id' => $checkout->session_id ?? 'cs_test_ready', 'object' => 'checkout.session',
            'mode' => 'subscription', 'status' => 'complete', 'payment_status' => 'paid',
            'customer' => $checkout->customer_id, 'client_reference_id' => $checkout->attempt_id,
            'subscription' => $subscription,
        ]);
    }

    private function invoice(string $name = 'first', ?int $start = null, string $interval = 'month', bool $paid = true): array
    {
        $start ??= now()->subDay()->timestamp;
        $end = $start + ($interval === 'month' ? 30 : 365) * 86400;
        $price = $this->price($interval);
        $amount = $price['unit_amount'];

        return $this->event($name, $paid ? 'invoice.paid' : 'invoice.payment_failed', now()->timestamp, [
            'id' => 'in_'.$name, 'object' => 'invoice', 'subscription' => 'sub_owner',
            'currency' => 'gbp', 'billing_reason' => $name === 'first' ? 'subscription_create' : 'subscription_cycle',
            'collection_method' => 'charge_automatically', 'paid' => $paid, 'paid_out_of_band' => false,
            'payment_intent' => 'pi_'.$name, 'charge' => $paid ? 'ch_'.$name : null,
            'status' => $paid ? 'paid' : 'open',
            'amount_due' => $amount, 'amount_paid' => $paid ? $amount : 0, 'amount_remaining' => $paid ? 0 : $amount,
            'lines' => ['object' => 'list', 'has_more' => false, 'data' => [[
                'object' => 'line_item', 'type' => 'subscription', 'subscription' => 'sub_owner',
                'proration' => false, 'quantity' => 1, 'amount' => $amount, 'currency' => 'gbp',
                'price' => $price, 'period' => ['start' => $start, 'end' => $end],
            ]]],
        ]);
    }

    private function lifecycle(string $name, string $status, int $created, bool $scheduled = false): array
    {
        return $this->event($name, $status === 'canceled' ? 'customer.subscription.deleted' : 'customer.subscription.updated', $created, [
            'id' => 'sub_owner', 'object' => 'subscription', 'status' => $status, 'cancel_at_period_end' => $scheduled,
            'items' => ['object' => 'list', 'has_more' => false, 'data' => [[
                'object' => 'subscription_item', 'subscription' => 'sub_owner', 'quantity' => 1, 'price' => $this->price('month'),
            ]]],
        ]);
    }

    private function event(string $name, string $type, int $created, array $object): array
    {
        return [
            'id' => 'evt_'.$name, 'object' => 'event', 'type' => $type,
            'api_version' => '2025-02-24.acacia', 'livemode' => false, 'created' => $created,
            'data' => ['object' => $object + ['livemode' => false, 'customer' => 'cus_owner']],
        ];
    }

    private function price(string $interval): array
    {
        return [
            'id' => 'price_'.$interval, 'object' => 'price', 'type' => 'recurring', 'livemode' => false,
            'unit_amount' => $interval === 'month' ? 900 : 9000, 'currency' => 'gbp',
            'recurring' => ['interval' => $interval, 'interval_count' => 1, 'usage_type' => 'licensed'],
        ];
    }

    private function deliver(array $event): TestResponse
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $time = now()->timestamp;

        return $this->requestBody($body, 'v0=ignored,v1='.str_repeat('0', 64).','.$this->signature($body, $time));
    }

    private function signature(string $body, int $time): string
    {
        return 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$body, self::SECRET);
    }

    private function requestBody(string $body, string $header): TestResponse
    {
        return $this->call('POST', self::PATH, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $header,
        ], $body);
    }
}
