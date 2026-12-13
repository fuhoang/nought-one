<?php

namespace App\Services\Billing;

use App\Models\AccountEntitlement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

final class BillingReconciliation
{
    public function __construct(private StripeFixtureVerifier $verifier) {}

    /**
     * Apply one subscription's signed fixture deliveries atomically, including any missed events.
     * No provider state is inferred from omitted events.
     *
     * @param  list<array{body: string, signature: string}>  $deliveries
     * @return array{applied: int, duplicates: int, stale: int, coverage_changed: bool}
     */
    public function reconcile(array $deliveries, bool $refresh = true): array
    {
        $this->verifier->assertEnabled();
        abort_if($deliveries === [] || count($deliveries) > 100, 422, 'Invalid billing batch.');
        $at = CarbonImmutable::now('UTC');
        $facts = array_map(fn (array $delivery) => $this->verifier->verify($delivery['body'], $delivery['signature'], $at), $deliveries);
        $first = $facts[0];
        foreach ($facts as $fact) {
            abort_unless($fact['subscription'] === $first['subscription'] && $fact['customer'] === $first['customer'],
                422, 'A billing batch must match one subscription.');
        }

        $connection = DB::connection();
        $mapping = $connection->table('billing_customers')
            ->where('provider_account_id', $first['account'])
            ->where('provider_customer_id', $first['customer'])->first(['id', 'user_id']);
        abort_if($mapping === null, 422, 'Untrusted billing mapping.');

        return $connection->transaction(function () use ($connection, $mapping, $facts, $first, $refresh): array {
            // Use the same owner-first lock as card mutations, then revalidate the mapping.
            $owner = User::on($connection->getName())->whereKey($mapping->user_id)->lockForUpdate()->first();
            abort_if($owner === null, 422, 'Untrusted billing mapping.');
            $customer = $connection->table('billing_customers')->where('id', $mapping->id)
                ->where('user_id', $owner->id)->where('provider_account_id', $first['account'])
                ->where('provider_customer_id', $first['customer'])
                ->lockForUpdate()->first(['id']);
            abort_if($customer === null, 422, 'Untrusted billing mapping.');
            $subscription = $connection->table('billing_subscriptions')->where('billing_customer_id', $customer->id)
                ->where('provider_subscription_id', $first['subscription'])
                ->lockForUpdate()->first();
            abort_if($subscription === null, 422, 'Untrusted billing mapping.');
            foreach ($facts as $fact) {
                abort_if(isset($fact['price']) && $fact['price'] !== $subscription->provider_price_id, 422, 'Untrusted billing price.');
            }

            // Use transaction time for projection; a request can wait across a coverage boundary.
            $at = CarbonImmutable::now('UTC');
            $result = ['applied' => 0, 'duplicates' => 0, 'stale' => 0, 'coverage_changed' => false];
            // Chronology comes from verified facts. Stable ordering is only for reproducible batches.
            usort($facts, fn (array $left, array $right) => [$left['created'], $left['event']] <=> [$right['created'], $right['event']]);
            foreach ($facts as $fact) {
                $fingerprint = hash('sha256', json_encode($fact, JSON_THROW_ON_ERROR));
                $ledger = $connection->table('billing_events')->where('provider_account_id', $fact['account'])
                    ->where('provider_event_id', $fact['event']);
                $inserted = $connection->table('billing_events')->insertOrIgnore([
                    'billing_subscription_id' => $subscription->id,
                    'provider_account_id' => $fact['account'],
                    'provider_event_id' => $fact['event'],
                    'provider_created_at' => $this->timestamp($fact['created']),
                    'processed_at' => $at->toIso8601String(),
                    'event_type' => $fact['type'],
                    'fingerprint' => $fingerprint,
                    'outcome' => 'applied',
                ]);
                if ($inserted === 0) {
                    $previous = $ledger->first();
                    abort_unless($previous?->billing_subscription_id === $subscription->id
                        && $previous->fingerprint === $fingerprint, 409, 'Conflicting billing event.');
                    $result['duplicates']++;

                    continue;
                }

                if (isset($fact['invoice'])) {
                    $this->recordPeriod($connection, $subscription->id, $fact);
                } elseif (! $this->recordLifecycle($connection, $subscription, $fact)) {
                    $ledger->update(['outcome' => 'stale']);
                    $result['stale']++;

                    continue;
                }
                $result['applied']++;
            }

            // Project all known facts before releasing the owner lock. No cards are mutated here;
            // archive/restore and quota paths will then read the committed coverage under that lock.
            if ($refresh || $result['applied'] > 0) {
                $result['coverage_changed'] = $this->projectCoverage($connection, $owner, $customer->id, $at);
            }

            return $result;
        }, 3);
    }

    private function recordPeriod(Connection $connection, string $subscriptionId, array $fact): void
    {
        $period = $connection->table('billing_periods')->where('billing_subscription_id', $subscriptionId)
            ->where('provider_invoice_id', $fact['invoice']);
        $existing = $period->first();
        if ($existing === null) {
            $inserted = $connection->table('billing_periods')->insertOrIgnore([
                'billing_subscription_id' => $subscriptionId,
                'provider_invoice_id' => $fact['invoice'],
                'starts_at' => $this->timestamp($fact['start']),
                'ends_at' => $this->timestamp($fact['end']),
                'verified_paid' => $fact['paid'],
                'failed_renewal' => $fact['failed_renewal'],
            ]);
            abort_unless($inserted === 1, 409, 'Invoice is already linked to another subscription.');

            return;
        }

        abort_unless(CarbonImmutable::parse($existing->starts_at)->timestamp === $fact['start']
            && CarbonImmutable::parse($existing->ends_at)->timestamp === $fact['end'], 409, 'Conflicting invoice period.');
        $period->update([
            'verified_paid' => $existing->verified_paid || $fact['paid'],
            'failed_renewal' => $existing->failed_renewal || $fact['failed_renewal'],
        ]);
    }

    private function recordLifecycle(Connection $connection, object $subscription, array $fact): bool
    {
        $latest = $subscription->lifecycle_event_at === null
            ? null : CarbonImmutable::parse($subscription->lifecycle_event_at)->timestamp;
        if ($latest !== null && $fact['created'] <= $latest) {
            abort_if($fact['created'] === $latest && ($subscription->status !== $fact['status']
                || $subscription->cancel_at_period_end !== $fact['cancel_at_period_end']), 409, 'Ambiguous subscription chronology.');

            return false;
        }

        abort_if(in_array($subscription->status, ['canceled', 'incomplete_expired'], true)
            && $subscription->status !== $fact['status'], 409, 'Conflicting terminal subscription state.');

        $changes = [
            'status' => $fact['status'],
            'cancel_at_period_end' => $fact['cancel_at_period_end'],
            'lifecycle_event_at' => $this->timestamp($fact['created']),
        ];
        $connection->table('billing_subscriptions')->where('id', $subscription->id)->update($changes);
        foreach ($changes as $field => $value) {
            $subscription->{$field} = $value;
        }

        return true;
    }

    private function projectCoverage(Connection $connection, User $owner, string $customerId, CarbonImmutable $at): bool
    {
        $coverage = $owner->accountEntitlement()->first() ?? new AccountEntitlement;
        $subscriptions = $connection->table('billing_subscriptions')->where('billing_customer_id', $customerId)->select('id');
        $periods = $connection->table('billing_periods')->whereIn('billing_subscription_id', $subscriptions);
        $verified = (clone $periods)->where('verified_paid', true)->get(['billing_subscription_id', 'starts_at', 'ends_at']);
        $paid = $verified
            ->map(fn (object $period) => [CarbonImmutable::parse($period->starts_at), CarbonImmutable::parse($period->ends_at)])
            ->all();
        if ($coverage->coverage_starts_at !== null) {
            $paid[] = [$coverage->coverage_starts_at, $coverage->paid_through_at];
            // A historical event cannot replace coverage already scheduled in the access record.
            $at = $at->max($coverage->coverage_starts_at);
        }
        usort($paid, fn (array $left, array $right) => $left[0] <=> $right[0]);

        $start = $end = null;
        foreach ($paid as [$from, $to]) {
            if ($end === null || $from->greaterThan($end)) {
                if ($from->greaterThan($at)) {
                    break;
                }
                $start = $from;
            }
            $end = $end === null ? $to : $end->max($to);
        }
        if ($end === null) {
            return false;
        }

        $renewingSubscriptions = $verified->filter(fn (object $period) => CarbonImmutable::parse($period->ends_at)->equalTo($end))
            ->pluck('billing_subscription_id')->unique();
        $failed = $coverage->failed_renewal_at?->equalTo($end)
            || (clone $periods)->where('starts_at', $end->toIso8601String())
                ->whereIn('billing_subscription_id', $renewingSubscriptions)
                ->where('failed_renewal', true)->where('verified_paid', false)->exists();
        $coverage->forceFill([
            'coverage_starts_at' => $start->utc(),
            'paid_through_at' => $end->utc(),
            'failed_renewal_at' => $failed ? $end->utc() : null,
            'grace_until_at' => $failed ? $end->utc()->addDays(7) : null,
        ]);
        if (! $coverage->isDirty()) {
            return false;
        }

        $owner->accountEntitlement()->save($coverage);

        return true;
    }

    private function timestamp(int $seconds): string
    {
        return CarbonImmutable::createFromTimestampUTC($seconds)->toIso8601String();
    }
}
