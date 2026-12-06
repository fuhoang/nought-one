<?php

namespace Tests\Feature\Entitlements;

use App\Models\AccountEntitlement;
use App\Models\User;
use App\Services\Entitlements;
use App\Support\PlanId;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AccountEntitlementTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_and_existing_users_without_an_entitlement_resolve_to_free(): void
    {
        $at = CarbonImmutable::parse('2026-12-06T00:00:00Z');
        $resolver = new Entitlements;

        foreach ([User::factory()->unverified()->create(), User::factory()->create(['created_at' => $at->subYear()])] as $user) {
            $this->assertNull($user->accountEntitlement);
            $this->assertSame(PlanId::Free, $resolver->effectivePlan($user->accountEntitlement, $at));
            $this->assertFalse($resolver->inTransition($user->accountEntitlement, $at));
        }

        $this->assertDatabaseCount('account_entitlements', 0);
    }

    #[DataProvider('coverageCases')]
    public function test_effective_plan_at_coverage_and_grace_boundaries(
        string $instant,
        array $overrides,
        PlanId $expected,
        bool $persist = true,
    ): void {
        $user = User::factory()->create();
        $entitlement = (new AccountEntitlement)->forceFill(array_replace([
            'coverage_starts_at' => '2026-11-06T00:00:00Z',
            'paid_through_at' => '2026-12-06T00:00:00Z',
        ], $overrides));

        if ($persist) {
            $user->accountEntitlement()->save($entitlement);
            $entitlement = $user->accountEntitlement;
        }

        $this->assertSame($expected, (new Entitlements)->effectivePlan($entitlement, CarbonImmutable::parse($instant)));
    }

    public static function coverageCases(): array
    {
        $grace = [
            'failed_renewal_at' => '2026-12-06T00:00:00Z',
            'grace_until_at' => '2026-12-13T00:00:00Z',
        ];

        return [
            'future coverage' => ['2026-11-05T23:59:59.999999Z', [], PlanId::Free],
            'exact coverage start' => ['2026-11-06T00:00:00Z', [], PlanId::Pro],
            'paid coverage' => ['2026-12-05T23:59:59.999999Z', [], PlanId::Pro],
            'exact paid expiry without grace' => ['2026-12-06T00:00:00Z', [], PlanId::Free],
            'confirmed contiguous paid extension' => ['2026-12-06T00:00:00Z', ['paid_through_at' => '2027-01-06T00:00:00Z'], PlanId::Pro],
            'new paid interval does not cover preceding lapse' => ['2026-12-06T00:00:00Z', ['coverage_starts_at' => '2026-12-07T00:00:00Z', 'paid_through_at' => '2027-01-07T00:00:00Z'], PlanId::Free],
            'renewal grace starts at paid expiry' => ['2026-12-06T00:00:00Z', $grace, PlanId::Pro],
            'last instant of renewal grace' => ['2026-12-12T23:59:59.999999Z', $grace, PlanId::Pro],
            'exact grace expiry with offset' => ['2026-12-13T01:00:00+01:00', $grace, PlanId::Free],
            'retry cannot move grace deadline' => ['2026-12-13T00:00:00Z', [...$grace, 'grace_until_at' => '2026-12-14T00:00:00Z'], PlanId::Free, false],
            'failure not tied to paid boundary' => ['2026-12-07T00:00:00Z', [...$grace, 'failed_renewal_at' => '2026-12-07T00:00:00Z'], PlanId::Free, false],
            'initial payment failure without prior coverage' => ['2026-12-06T00:00:00Z', [...$grace, 'coverage_starts_at' => null, 'paid_through_at' => null], PlanId::Free, false],
            'suspension overrides paid coverage' => ['2026-12-05T00:00:00Z', ['suspended_at' => '2026-12-04T00:00:00Z'], PlanId::Free],
            'revocation overrides paid coverage' => ['2026-12-05T00:00:00Z', ['revoked_at' => '2026-12-04T00:00:00Z'], PlanId::Free],
            'suspension overrides grace' => ['2026-12-07T00:00:00Z', [...$grace, 'suspended_at' => '2026-12-06T00:00:00Z'], PlanId::Free],
            'revocation overrides grace' => ['2026-12-07T00:00:00Z', [...$grace, 'revoked_at' => '2026-12-06T00:00:00Z'], PlanId::Free],
        ];
    }

    public function test_database_rejects_grace_extension_after_a_retry(): void
    {
        $user = User::factory()->create();
        $entitlement = (new AccountEntitlement)->forceFill([
            'coverage_starts_at' => '2026-11-06T00:00:00Z',
            'paid_through_at' => '2026-12-06T00:00:00Z',
            'failed_renewal_at' => '2026-12-06T00:00:00Z',
            'grace_until_at' => '2026-12-13T00:00:00Z',
        ]);
        $user->accountEntitlement()->save($entitlement);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('account_entitlements_grace_window');

        $entitlement->grace_until_at = '2026-12-14T00:00:00Z';
        $entitlement->save();
    }

    public function test_transition_is_explicit_and_independent_of_payment(): void
    {
        $resolver = new Entitlements;
        $user = User::factory()->create();
        $start = CarbonImmutable::parse('2026-12-06T00:00:00Z');
        $end = $start->addDays(30);
        $user->accountEntitlement()->save((new AccountEntitlement)->forceFill([
            'transition_starts_at' => $start,
            'transition_expires_at' => $end,
        ]));

        $this->assertFalse($resolver->inTransition($user->accountEntitlement, $start->subMicrosecond()));
        $this->assertTrue($resolver->inTransition($user->accountEntitlement, $start));
        $this->assertSame(PlanId::Free, $resolver->effectivePlan($user->accountEntitlement, $start));
        $this->assertFalse($resolver->inTransition($user->accountEntitlement, $end));
    }

    public function test_different_paid_period_lengths_share_one_product_catalogue(): void
    {
        $resolver = new Entitlements;
        $start = CarbonImmutable::parse('2026-12-06T00:00:00Z');

        foreach ([$start->addMonth(), $start->addYear()] as $end) {
            $coverage = (new AccountEntitlement)->forceFill(['coverage_starts_at' => $start, 'paid_through_at' => $end]);
            $plan = $resolver->effectivePlan($coverage, $start);

            $this->assertSame(PlanId::Pro, $plan);
            $this->assertSame(10, $resolver->limitsAndCatalogue($plan)['creation_limit']);
            $this->assertSame(10, $resolver->limitsAndCatalogue($plan)['non_archived_limit']);
        }
    }

    public function test_planned_premium_capabilities_are_not_implemented_or_enforced(): void
    {
        $resolver = new Entitlements;
        $free = $resolver->limitsAndCatalogue(PlanId::Free);
        $pro = $resolver->limitsAndCatalogue(PlanId::Pro);

        $this->assertSame(2, $free['creation_limit']);
        $this->assertSame(2, $free['non_archived_limit']);
        $this->assertSame(['minimal', 'centered', 'compact'], $free['templates']);
        $this->assertSame([7, 30], $free['analytics_days']);
        $this->assertSame([7, 30, 90], $pro['analytics_days']);
        $this->assertNotEmpty($pro['planned_features']);
        $this->assertSame([], array_intersect($pro['planned_features'], $resolver->implementedFeatures()));
        $this->assertFalse($resolver->enforcementEnabled());
    }
}
