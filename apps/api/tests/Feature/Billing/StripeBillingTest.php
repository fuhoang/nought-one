<?php

namespace Tests\Feature\Billing;

use App\Models\Card;
use App\Models\User;
use App\Services\Billing\BillingReconciliation;
use App\Services\Billing\StripeFixtureVerifier;
use App\Services\CardAvailability;
use App\Services\Entitlements;
use App\Support\PlanId;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class StripeBillingTest extends TestCase
{
    use DatabaseMigrations;

    private const PATH = '/api/v1/billing/stripe/fixtures';

    private const SECRET = 'whsec_local_fixture_not_a_real_provider_secret';

    private User $owner;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->startOfSecond();
        $this->travelTo($this->now);
        config([
            'billing.fixture_intake_enabled' => true,
            'billing.fixture_secret' => self::SECRET,
            'billing.fixture_account' => 'acct_fixture',
            'entitlements.enforcement_enabled' => false,
        ]);
        $this->owner = User::factory()->create();
        $this->map($this->owner, 'owner');
    }

    public function test_default_off_and_non_testing_environments_never_accept_fixtures(): void
    {
        $event = $this->invoice('one', -30, 0);
        config(['billing.fixture_intake_enabled' => false]);
        $this->deliver($event)->assertNotFound();
        config(['billing.fixture_intake_enabled' => true]);
        $this->app->instance('env', 'production');
        try {
            $this->deliver($event)->assertNotFound();
        } finally {
            $this->app->instance('env', 'testing');
        }
        $this->assertDatabaseCount('billing_events', 0);
    }

    public function test_signature_covers_exact_bytes_and_allows_a_valid_v1_among_rotated_signatures(): void
    {
        $fixture = $this->signed($this->invoice('one', -30, 0));
        $this->request($fixture['body'].' ', $fixture['signature'])->assertBadRequest();
        $this->request($fixture['body'], 't='.$this->now->timestamp.',v0='.str_repeat('a', 64))->assertBadRequest();
        $this->request($fixture['body'], $fixture['signature'].',t='.$this->now->timestamp)->assertBadRequest();
        $this->request($fixture['body'], $fixture['signature'].',v1='.str_repeat('a', 64))->assertNoContent();
        $this->request($fixture['body'], $fixture['signature'])->assertNoContent();
        $this->assertDatabaseCount('billing_events', 1);
        $this->assertDatabaseCount('billing_periods', 1);
    }

    #[TestWith([-301, 400])]
    #[TestWith([301, 400])]
    #[TestWith([-300, 204])]
    #[TestWith([300, 204])]
    public function test_signature_time_window_is_bounded_in_both_directions(int $offset, int $status): void
    {
        $fixture = $this->signed($this->invoice('one', -30, 0), $this->now->timestamp + $offset);
        $this->request($fixture['body'], $fixture['signature'])->assertStatus($status);
        $this->assertDatabaseCount('billing_events', $status === 204 ? 1 : 0);
    }

    public function test_environment_types_and_trusted_mapping_are_validated_before_writes(): void
    {
        $other = User::factory()->create();
        $this->map($other, 'other');
        $event = $this->invoice('one', -30, 0);
        $this->deliver(array_replace($event, ['livemode' => true]))->assertUnprocessable();
        $this->deliver(array_replace($event, ['account' => 'acct_other']))->assertUnprocessable();
        $this->deliver(array_replace($event, ['api_version' => 'unsupported']))->assertUnprocessable();
        $this->deliver(array_replace($event, ['type' => 'charge.refunded']))->assertUnprocessable();
        $wrong = $event;
        $wrong['data']['object']['customer'] = 'cus_other';
        $this->deliver($wrong)->assertUnprocessable();
        $wrong['data']['object']['customer'] = 'cus_unknown';
        $this->deliver($wrong)->assertUnprocessable();
        $wrong = $event;
        $wrong['data']['object']['lines']['data'][0]['price']['id'] = 'price_unknown';
        $this->deliver($wrong)->assertUnprocessable();
        $this->assertDatabaseCount('billing_events', 0);
        $this->assertDatabaseCount('account_entitlements', 0);

        $event['data']['object']['metadata'] = ['user_id' => $other->id];
        $this->deliver($event)->assertNoContent();
        $this->assertNotNull($this->owner->accountEntitlement()->first());
        $this->assertNull($other->accountEntitlement()->first());

        $conflict = $this->invoice('one', -30, 0, suffix: 'other');
        $this->deliver($conflict)->assertConflict();
        $this->deliver($this->invoice('differentEvent', -30, 0, id: 'one', suffix: 'other'))->assertConflict();
        $this->assertDatabaseCount('billing_events', 1);
    }

    public function test_first_failure_and_verified_renewals_follow_entitlement_rules(): void
    {
        $this->deliver($this->invoice('initialFailure', -30, 0, paid: false, first: true))->assertNoContent();
        $this->assertNull($this->owner->accountEntitlement()->first());
        $this->deliver($this->invoice('initialPaid', -30, 0, id: 'initialFailure', first: true))->assertNoContent();
        $this->assertSame(PlanId::Pro, $this->planAt($this->now->subSecond()));
        $this->assertSame(PlanId::Free, $this->planAt($this->now));

        $this->deliver($this->invoice('cycleFailure', 0, 30, paid: false))->assertNoContent();
        $this->assertSame(PlanId::Pro, $this->planAt($this->now->addDays(7)->subSecond()));
        $this->assertSame(PlanId::Free, $this->planAt($this->now->addDays(7)));
        $this->travelTo($this->now->addDays(2));
        $retry = $this->invoice('retry', 0, 30, paid: false, id: 'cycleFailure');
        $retry['created'] = $this->now->addDays(2)->timestamp;
        $this->deliver($retry)->assertNoContent();
        $this->assertTrue($this->owner->accountEntitlement()->first()->grace_until_at->equalTo($this->now->addDays(7)));

        $this->deliver($this->invoice('renewedLate', 0, 30, id: 'cycleFailure'))->assertNoContent();
        $coverage = $this->owner->accountEntitlement()->firstOrFail();
        $this->assertTrue($coverage->coverage_starts_at->equalTo($this->now->subDays(30)));
        $this->assertTrue($coverage->paid_through_at->equalTo($this->now->addDays(30)));
        $this->assertNull($coverage->failed_renewal_at);
        $this->assertNull($coverage->grace_until_at);
    }

    public function test_old_failures_and_lifecycle_events_cannot_erase_newer_verified_state(): void
    {
        $this->deliver($this->invoice('renewed', -1, 29))->assertNoContent();
        $this->deliver($this->invoice('failedOld', -1, 29, paid: false, id: 'renewed', createdOffset: -100))->assertNoContent();
        $this->deliver($this->lifecycle('cancelScheduled', -10, true))->assertNoContent();
        $this->deliver($this->lifecycle('oldActive', -20, false))->assertNoContent();
        $this->deliver($this->lifecycle('ambiguous', -10, false))->assertConflict();
        $this->assertDatabaseHas('billing_subscriptions', ['provider_subscription_id' => 'sub_owner', 'cancel_at_period_end' => true]);
        $deleted = $this->lifecycle('deleted', 0, false);
        $deleted['type'] = 'customer.subscription.deleted';
        $deleted['data']['object']['status'] = 'canceled';
        $this->deliver($deleted)->assertNoContent();
        $this->deliver($this->lifecycle('oldUpdateAfterDeletion', -5, false))->assertNoContent();
        $this->assertDatabaseHas('billing_subscriptions', ['provider_subscription_id' => 'sub_owner', 'status' => 'canceled']);
        $this->assertDatabaseHas('billing_events', ['provider_event_id' => 'evt_oldActive', 'outcome' => 'stale']);
        $this->assertDatabaseMissing('billing_events', ['provider_event_id' => 'evt_ambiguous']);
        $this->assertSame(PlanId::Pro, $this->planAt($this->now->addDays(28)));
        $this->assertSame(PlanId::Free, $this->planAt($this->now->addDays(29)));
    }

    public function test_historical_invoice_cannot_replace_scheduled_local_coverage(): void
    {
        $this->owner->accountEntitlement()->forceCreate([
            'coverage_starts_at' => $this->now->addDay(), 'paid_through_at' => $this->now->addDays(31),
        ]);
        $this->deliver($this->invoice('historical', -30, -1))->assertNoContent();
        $this->assertSame(PlanId::Free, $this->planAt($this->now));
        $this->assertSame(PlanId::Pro, $this->planAt($this->now->addDay()));
        $this->assertDatabaseCount('billing_periods', 1);
    }

    public function test_coverage_restarts_after_a_real_gap_and_never_clears_holds_or_restores_cards(): void
    {
        $this->deliver($this->invoice('older', -60, -30))->assertNoContent();
        $coverage = $this->owner->accountEntitlement()->firstOrFail();
        $coverage->forceFill([
            'suspended_at' => $this->now->subDay(),
            'revoked_at' => $this->now->subDay(),
            'transition_starts_at' => $this->now->subDay(),
            'transition_expires_at' => $this->now->addDays(29),
        ])->save();
        $card = Card::factory()->for($this->owner)->create();
        $card->forceFill(['archived_at' => $this->now])->save();

        $this->deliver($this->invoice('current', -2, 28))->assertNoContent();
        $coverage->refresh();
        $this->assertTrue($coverage->coverage_starts_at->equalTo($this->now->subDays(2)));
        $this->assertTrue($coverage->suspended_at->equalTo($this->now->subDay()));
        $this->assertTrue($coverage->revoked_at->equalTo($this->now->subDay()));
        $this->assertTrue($coverage->transition_expires_at->equalTo($this->now->addDays(29)));
        $this->assertSame(PlanId::Free, $this->planAt($this->now));
        $this->assertNotNull($card->fresh()->archived_at);
    }

    public function test_replacement_subscription_can_establish_coverage_but_cannot_claim_the_old_subscriptions_grace(): void
    {
        $this->deliver($this->invoice('old', -30, 0))->assertNoContent();
        $customer = DB::table('billing_customers')->where('user_id', $this->owner->id)->value('id');
        $this->subscription($customer, 'replacement');
        $failed = $this->invoice('replacementFailure', 0, 30, paid: false, suffix: 'replacement');
        $failed['data']['object']['customer'] = 'cus_owner';
        $this->deliver($failed)->assertNoContent();
        $this->assertSame(PlanId::Free, $this->planAt($this->now));
        $paid = $this->invoice('replacementPaid', 1, 31, first: true, suffix: 'replacement');
        $paid['data']['object']['customer'] = 'cus_owner';
        $this->travelTo($this->now->addDay());
        $this->deliver($paid)->assertNoContent();
        $coverage = $this->owner->accountEntitlement()->firstOrFail();
        $this->assertTrue($coverage->coverage_starts_at->equalTo($this->now->addDay()));
        $this->assertSame(PlanId::Pro, $this->planAt($this->now->addDay()));
    }

    public function test_reconciliation_recovers_missed_coverage_before_retention_can_archive_cards(): void
    {
        $this->deliver($this->invoice('original', -30, -1))->assertNoContent();
        Card::factory()->for($this->owner)->count(4)->create();
        $batch = [
            $this->signed($this->invoice('next', -1, 29)),
            $this->signed($this->invoice('original', -30, -1)),
            $this->signed($this->invoice('delay', -1, 29, paid: false, id: 'next', createdOffset: -50)),
        ];

        $result = app(BillingReconciliation::class)->reconcile($batch);
        $this->assertSame(['applied' => 2, 'duplicates' => 1, 'stale' => 0, 'coverage_changed' => true], $result);
        // Simulate the existing commercial policy only in this isolated test process.
        config(['entitlements.enforcement_enabled' => true]);
        $this->assertSame(0, app(CardAvailability::class)->reconcile($this->owner));
        $this->assertSame(4, $this->owner->cards()->whereNull('archived_at')->count());
        $this->assertTrue($this->owner->accountEntitlement()->firstOrFail()->coverage_starts_at->equalTo($this->now->subDays(30)));
    }

    public function test_a_transaction_failure_leaves_no_success_marker_and_the_same_delivery_is_retryable(): void
    {
        $valid = $this->invoice('first', -30, 0);
        $conflict = $this->invoice('second', -29, 1, id: 'first');
        try {
            app(BillingReconciliation::class)->reconcile([$this->signed($valid), $this->signed($conflict)]);
            $this->fail('Expected conflicting invoice to roll back the batch.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('billing_periods', 0);
        $this->assertDatabaseCount('billing_events', 0);
        $this->assertDatabaseCount('account_entitlements', 0);
        $this->deliver($valid)->assertNoContent();
        $this->assertDatabaseCount('billing_events', 1);
        $this->assertDatabaseCount('account_entitlements', 1);
    }

    public function test_local_reconciliation_command_reports_new_and_replayed_fixtures(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'billing-fixture-');
        try {
            file_put_contents($file, json_encode([$this->signed($this->invoice('recovered', -1, 29))], JSON_THROW_ON_ERROR));
            $this->artisan('billing:reconcile-fixtures', ['file' => $file])
                ->expectsOutput('{"applied":1,"duplicates":0,"stale":0,"coverage_changed":true}')->assertSuccessful();
            $this->artisan('billing:reconcile-fixtures', ['file' => $file])
                ->expectsOutput('{"applied":0,"duplicates":1,"stale":0,"coverage_changed":false}')->assertSuccessful();
        } finally {
            unlink($file);
        }
    }

    public function test_additive_schema_upgrade_keeps_previous_access_and_does_not_backfill(): void
    {
        $migration = require database_path('migrations/2026_12_12_000002_create_billing_persistence_tables.php');
        $webhooks = require database_path('migrations/2026_12_16_000001_create_stripe_test_webhook_events.php');
        $webhooks->down();
        $migration->down();
        $this->owner->accountEntitlement()->forceCreate([
            'coverage_starts_at' => $this->now->subDay(), 'paid_through_at' => $this->now->addDay(),
        ]);
        $migration->up();
        $webhooks->up();
        $this->assertDatabaseCount('billing_customers', 0);
        $this->assertDatabaseCount('billing_subscriptions', 0);
        $this->assertDatabaseCount('billing_events', 0);
        $this->assertDatabaseCount('billing_periods', 0);
        $this->assertSame(PlanId::Pro, $this->planAt($this->now));
        $this->actingAs($this->owner)->getJson('/api/v1/me/entitlements')->assertOk()
            ->assertJsonPath('data.plan', 'pro')->assertJsonPath('data.enforcement_enabled', false);
    }

    public function test_concurrent_duplicates_wait_for_the_owner_and_commit_one_ledger_entry(): void
    {
        $fixture = $this->signed($this->invoice('race', -15, 15));
        $other = User::factory()->create();
        $this->map($other, 'other');
        $workers = [];
        DB::beginTransaction();
        try {
            User::query()->lockForUpdate()->findOrFail($this->owner->id);
            for ($index = 0; $index < 2; $index++) {
                $name = 'billing-'.Str::random(16);
                $worker = $this->worker($name, $fixture);
                $workers[] = $worker;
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
            // The locked owner has not been processed by either worker.
            $this->assertDatabaseCount('billing_events', 0);
            $independent = $this->worker('billing-independent-'.Str::random(8), $this->signed(
                $this->invoice('independent', -15, 15, suffix: 'other'),
            ));
            try {
                $independent->wait();
                $this->assertTrue($independent->isSuccessful(), $independent->getErrorOutput());
                $this->assertSame(1, json_decode($independent->getOutput(), true, flags: JSON_THROW_ON_ERROR)['applied']);
            } finally {
                $independent->stop(0);
            }
            DB::commit();
            $counts = [];
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
                $counts[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR)['duplicates'];
            }
            sort($counts);
            $this->assertSame([0, 1], $counts);
            $this->assertDatabaseCount('billing_events', 2);
            $this->assertDatabaseCount('billing_periods', 2);
            $this->assertDatabaseCount('account_entitlements', 2);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($workers as $worker) {
                $worker->stop(0);
            }
        }
    }

    private function worker(string $name, array $fixture): Process
    {
        $worker = new Process([PHP_BINARY, '-r', <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $db = $app['db']->connection();
            if (! $app->environment('testing') || $db->getDriverName() !== 'pgsql' || $db->getDatabaseName() !== 'nought_one_test') {
                throw new RuntimeException('Billing workers require isolated PostgreSQL.');
            }
            $db->selectOne("select set_config('application_name', ?, false)", [$argv[1]]);
            $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            echo json_encode($app->make(App\Services\Billing\BillingReconciliation::class)->reconcile([$input]));
            PHP, '--', $name], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '',
            'DB_DATABASE' => 'nought_one_test', 'ENTITLEMENT_ENFORCEMENT_ENABLED' => 'false',
            'BILLING_FIXTURE_INTAKE_ENABLED' => 'true', 'BILLING_FIXTURE_SECRET' => self::SECRET,
            'BILLING_FIXTURE_ACCOUNT' => 'acct_fixture',
        ], json_encode($fixture, JSON_THROW_ON_ERROR), 30);
        $worker->start();

        return $worker;
    }

    private function map(User $user, string $suffix): void
    {
        $id = (string) Str::uuid7();
        DB::table('billing_customers')->insert([
            'id' => $id, 'user_id' => $user->id,
            'provider_account_id' => 'acct_fixture', 'provider_customer_id' => 'cus_'.$suffix,
        ]);
        $this->subscription($id, $suffix);
    }

    private function subscription(string $customerId, string $suffix): void
    {
        DB::table('billing_subscriptions')->insert([
            'id' => (string) Str::uuid7(), 'billing_customer_id' => $customerId,
            'provider_subscription_id' => 'sub_'.$suffix, 'provider_price_id' => 'price_fixture',
        ]);
    }

    private function invoice(string $event, int $start, int $end, bool $paid = true, bool $first = false, ?string $id = null, string $suffix = 'owner', int $createdOffset = 0): array
    {
        return $this->envelope($event, $paid ? 'invoice.payment_succeeded' : 'invoice.payment_failed', $createdOffset, [
            'object' => 'invoice', 'id' => 'in_'.($id ?? $event), 'livemode' => false,
            'customer' => 'cus_'.$suffix, 'subscription' => 'sub_'.$suffix,
            'billing_reason' => $first ? 'subscription_create' : 'subscription_cycle',
            'collection_method' => 'charge_automatically', 'paid' => $paid, 'status' => $paid ? 'paid' : 'open',
            'amount_paid' => $paid ? 1000 : 0,
            'lines' => ['has_more' => false, 'data' => [[
                'type' => 'subscription', 'subscription' => 'sub_'.$suffix, 'proration' => false,
                'price' => ['id' => 'price_fixture'],
                'period' => ['start' => $this->now->addDays($start)->timestamp, 'end' => $this->now->addDays($end)->timestamp],
            ]]],
        ]);
    }

    private function lifecycle(string $event, int $offset, bool $cancel): array
    {
        return $this->envelope($event, 'customer.subscription.updated', $offset, [
            'object' => 'subscription', 'id' => 'sub_owner', 'livemode' => false,
            'customer' => 'cus_owner', 'status' => 'active', 'cancel_at_period_end' => $cancel,
        ]);
    }

    private function envelope(string $event, string $type, int $offset, array $object): array
    {
        return [
            'object' => 'event', 'id' => 'evt_'.$event, 'type' => $type, 'livemode' => false,
            'created' => $this->now->addSeconds($offset)->timestamp, 'account' => 'acct_fixture',
            'api_version' => StripeFixtureVerifier::API_VERSION, 'data' => ['object' => $object],
        ];
    }

    private function signed(array $event, ?int $timestamp = null): array
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp ??= CarbonImmutable::now('UTC')->timestamp;
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, self::SECRET);

        return ['body' => $body, 'signature' => 't='.$timestamp.',v1='.$signature];
    }

    private function deliver(array $event): TestResponse
    {
        $fixture = $this->signed($event);

        return $this->request($fixture['body'], $fixture['signature']);
    }

    private function request(string $body, string $signature): TestResponse
    {
        return $this->call('POST', self::PATH, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $signature,
        ], $body);
    }

    private function planAt(CarbonImmutable $at): PlanId
    {
        return app(Entitlements::class)->effectivePlan($this->owner->accountEntitlement()->first(), $at);
    }
}
