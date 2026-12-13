<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use RuntimeException;

interface TransitionApprovalAuthority
{
    /**
     * Read the account's current active approval independently of any candidate.
     * Missing, withdrawn, and unrecognized states must return null.
     *
     * @throws RuntimeException If current authority data is unavailable.
     */
    public function currentActiveApproval(string $accountId, CarbonImmutable $at): ?ApprovedTransitionWindow;
}
