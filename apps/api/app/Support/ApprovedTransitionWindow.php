<?php

namespace App\Support;

use App\Models\AccountEntitlement;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Construct only from a trusted, current approval record, never entitlement dates alone. */
final readonly class ApprovedTransitionWindow
{
    public function __construct(
        public string $accountId,
        public string $approvalVersion,
        public CarbonImmutable $startsAt,
        public CarbonImmutable $expiresAt,
        public CarbonImmutable $approvedAt,
    ) {
        if (trim($accountId) === '' || trim($approvalVersion) === ''
            || $startsAt >= $expiresAt || $approvedAt >= $expiresAt) {
            throw new InvalidArgumentException('Invalid approved transition window.');
        }
    }

    public function matches(AccountEntitlement $entitlement, CarbonImmutable $at): bool
    {
        return $entitlement->user_id === $this->accountId
            && $entitlement->suspended_at === null && $entitlement->revoked_at === null
            && $this->approvedAt <= $at
            && $entitlement->transition_starts_at?->equalTo($this->startsAt)
            && $entitlement->transition_expires_at?->equalTo($this->expiresAt);
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            $this->accountId, $this->approvalVersion, $this->startsAt->toISOString(),
            $this->expiresAt->toISOString(), $this->approvedAt->toISOString(),
        ], JSON_THROW_ON_ERROR));
    }

    public function notificationId(TransitionMilestone $milestone): string
    {
        return hash('sha256', $this->fingerprint().':'.$milestone->value);
    }
}
