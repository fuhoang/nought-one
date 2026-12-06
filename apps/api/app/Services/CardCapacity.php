<?php

namespace App\Services;

use App\Models\AccountEntitlement;
use App\Models\Card;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;

final class CardCapacity
{
    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly CardAvailability $availability,
    ) {}

    /** @param array<string, mixed> $attributes */
    public function create(User $owner, array $attributes): Card
    {
        return $this->availability->mutate($owner, function (User $lockedOwner, ?AccountEntitlement $coverage, CarbonImmutable $at) use ($attributes): Card {
            $plan = $this->entitlements->effectivePlan($coverage, $at);
            $cards = $lockedOwner->cards();
            $total = $cards->count();

            if ($this->entitlements->enforcementEnabled()
                && $total >= $this->entitlements->limitsAndCatalogue($plan)['creation_limit']) {
                throw new HttpResponseException(response()->json([
                    'message' => 'You have reached your card limit.',
                    'code' => 'card_quota_exceeded',
                ], 409));
            }

            return $cards->create($attributes);
        });
    }
}
