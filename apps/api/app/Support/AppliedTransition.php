<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/** Evidence supplied by the authoritative operation log; there is no producer in Phase 12.3. */
final readonly class AppliedTransition
{
    public function __construct(
        public string $windowFingerprint,
        public string $operationId,
        public CarbonImmutable $appliedAt,
    ) {}

    public function confirms(ApprovedTransitionWindow $window, CarbonImmutable $at): bool
    {
        return trim($this->operationId) !== ''
            && $this->windowFingerprint === $window->fingerprint()
            && $this->appliedAt >= $window->expiresAt
            && $this->appliedAt <= $at;
    }
}
