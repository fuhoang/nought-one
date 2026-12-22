<?php

namespace App\Services\Billing;

use App\Models\AccountEntitlement;
use App\Models\User;
use App\Services\Entitlements;
use App\Support\PlanId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class CheckoutPreflight
{
    public function __construct(private SubscriptionCatalogue $catalogue, private Entitlements $entitlements) {}

    /**
     * Internal read-only contract. The actor must come from authentication, never the payload.
     * A successful result is not a reservation, paid entitlement, or Checkout Session.
     *
     * @param  array<string, mixed>  $selection
     * @return array{account_id: string, mode: 'test'|'live', provider_account_id: string, plan_id: 'pro', interval: string, price_id: string}
     */
    public function prepare(?User $actor, array $selection, CarbonImmutable $at): array
    {
        abort_unless($actor?->exists && ! $actor->isDirty($actor->getKeyName()), 401);
        $interval = $selection['interval'] ?? null;
        abort_unless(count($selection) === 2 && ($selection['plan_id'] ?? null) === PlanId::Pro->value
            && in_array($interval, SubscriptionCatalogue::INTERVALS, true), 422, 'Unsupported Checkout selection.');

        $stripe = $this->catalogue->validatedStripeConfiguration();
        abort_if($stripe === null, 503, 'Billing configuration is unavailable.');

        $accountId = $actor->getKey();
        $connection = DB::connection($actor->getConnectionName());
        abort_unless(User::on($connection->getName())->whereKey($accountId)->exists(), 401);

        // Phase 11 records carry no mode marker. Do not guess that an existing mapping is safe to reuse.
        abort_if($connection->table('billing_customers')->where('user_id', $accountId)->exists(),
            409, 'Existing billing account requires reconciliation before Checkout.');

        $coverage = AccountEntitlement::on($connection->getName())->find($accountId);
        abort_unless(self::permitsCoverage($coverage, $this->entitlements->effectivePlan($coverage, $at)),
            409, 'Account is not eligible for Checkout.');

        return [
            'account_id' => $accountId,
            'mode' => $stripe['mode'],
            'provider_account_id' => $stripe['account_id'],
            'plan_id' => PlanId::Pro->value,
            'interval' => $interval,
            'price_id' => $stripe['prices'][$interval]['price_id'],
        ];
    }

    public static function permitsCoverage(?AccountEntitlement $coverage, PlanId $plan): bool
    {
        return $coverage?->suspended_at === null && $coverage?->revoked_at === null && $plan !== PlanId::Pro;
    }
}
