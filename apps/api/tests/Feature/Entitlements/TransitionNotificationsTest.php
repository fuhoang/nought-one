<?php

namespace Tests\Feature\Entitlements;

use App\Models\AccountEntitlement;
use App\Models\Card;
use App\Models\User;
use App\Services\TransitionNotificationEmail;
use App\Services\TransitionNotificationPlanner;
use App\Support\AppliedTransition;
use App\Support\ApprovedTransitionWindow;
use App\Support\TransitionApprovalAuthority;
use App\Support\TransitionMilestone;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class TransitionNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private AccountEntitlement $entitlement;

    private ApprovedTransitionWindow $window;

    private TransitionNotificationPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        $start = CarbonImmutable::parse('2030-06-01T01:00:00+02:00');
        $this->entitlement = (new AccountEntitlement)->forceFill([
            'user_id' => 'fixture-account',
            'transition_starts_at' => $start,
            'transition_expires_at' => $start->addDays(45),
        ]);
        $this->window = new ApprovedTransitionWindow('fixture-account', 'v1', $start, $start->addDays(45), $start);
        $this->planner = $this->plannerWithCurrentApproval($this->window);
    }

    public function test_planning_is_disabled_by_default_and_requires_explicit_window_approval(): void
    {
        $at = $this->window->expiresAt->subDays(30);
        $this->assertSame([], $this->planner->plan($this->entitlement, $at, $this->window));

        config(['transition-notifications.planning_enabled' => true]);
        $this->assertSame([], $this->planner->plan($this->entitlement, $at));
    }

    #[DataProvider('reminderMilestones')]
    public function test_reminder_boundaries_and_duplicate_identity(TransitionMilestone $milestone, int $days): void
    {
        config(['transition-notifications.planning_enabled' => true]);
        $trigger = $this->window->expiresAt->utc()->subDays($days);
        $id = $this->window->notificationId($milestone);

        $this->assertSame([], $this->planner->plan($this->entitlement, $trigger->subMicrosecond(), $this->window));
        $planned = $this->planner->plan($this->entitlement, $trigger, $this->window);
        $this->assertSame('planned', $planned[$id]['state']);
        $this->assertSame($milestone, $planned[$id]['milestone']);
        $this->assertEquals($trigger, $planned[$id]['trigger_at']);
        $this->assertSame('planned', $this->planner->plan($this->entitlement, $trigger->addHour()->subMicrosecond(), $this->window)[$id]['state']);
        $this->assertSame([], $this->planner->plan($this->entitlement, $trigger->addHour(), $this->window));
        $this->assertSame('already_recorded', $this->planner->plan($this->entitlement, $trigger, $this->window, [$id])[$id]['state']);
    }

    public static function reminderMilestones(): array
    {
        return [
            '30 days' => [TransitionMilestone::ThirtyDays, 30],
            '7 days' => [TransitionMilestone::SevenDays, 7],
            '1 day' => [TransitionMilestone::OneDay, 1],
        ];
    }

    public function test_window_changes_cancellation_and_ineligible_accounts_invalidate_old_ledger_entries(): void
    {
        config(['transition-notifications.planning_enabled' => true]);
        $at = $this->window->expiresAt->subDays(7);
        $id = $this->window->notificationId(TransitionMilestone::SevenDays);

        foreach ([
            ['transition_expires_at' => $this->window->expiresAt->addDay()],
            ['transition_expires_at' => null],
            ['transition_starts_at' => $this->window->expiresAt],
            ['suspended_at' => $at],
            ['revoked_at' => $at],
        ] as $change) {
            $entitlement = (clone $this->entitlement)->forceFill($change);
            $this->assertSame([$id => ['state' => 'obsolete']], $this->planner->plan($entitlement, $at, $this->window, [$id]));
        }

        $this->assertSame([$id => ['state' => 'obsolete']], $this->planner->plan($this->entitlement, $at, recordedIds: [$id]));
        $new = new ApprovedTransitionWindow($this->window->accountId, 'v2', $this->window->startsAt, $this->window->expiresAt, $this->window->approvedAt);
        $result = $this->plannerWithCurrentApproval($new)->plan($this->entitlement, $at, $new, [$id]);
        $this->assertSame('obsolete', $result[$id]['state']);
        $this->assertSame('planned', $result[$new->notificationId(TransitionMilestone::SevenDays)]['state']);
    }

    public function test_authority_state_changes_reject_old_approvals_even_when_dates_are_reinstated(): void
    {
        config(['transition-notifications.planning_enabled' => true]);
        $at = $this->window->expiresAt->subDays(7);
        $oldId = $this->window->notificationId(TransitionMilestone::SevenDays);
        $new = new ApprovedTransitionWindow($this->window->accountId, 'v2', $this->window->startsAt, $this->window->expiresAt, $at);
        $authority = $this->createMock(TransitionApprovalAuthority::class);
        $authority->expects($this->exactly(5))->method('currentActiveApproval')
            ->with($this->window->accountId, $at)
            ->willReturnOnConsecutiveCalls($this->window, null, $new, $new, $new);
        $planner = new TransitionNotificationPlanner($authority);
        Mail::fake();
        Queue::fake();
        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->assertSame('planned', $planner->plan($this->entitlement, $at, $this->window)[$oldId]['state']);
        $this->assertSame([], $planner->plan($this->entitlement, $at, $this->window)); // Withdrawn.
        $this->assertSame([], $planner->plan($this->entitlement, $at, $this->window)); // Superseded.
        $this->assertSame('planned', $planner->plan($this->entitlement, $at, $new)[$new->notificationId(TransitionMilestone::SevenDays)]['state']);
        $this->assertSame([$oldId => ['state' => 'obsolete']], $planner->plan($this->entitlement, $at, $this->window, [$oldId]));

        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
    }

    public function test_missing_unavailable_or_mismatched_authority_fails_closed(): void
    {
        config(['transition-notifications.planning_enabled' => true]);
        $at = $this->window->expiresAt->subDays(7);
        $authority = $this->createStub(TransitionApprovalAuthority::class);
        $authority->method('currentActiveApproval')->willThrowException(new RuntimeException('Approval authority unavailable'));
        $otherAccount = new ApprovedTransitionWindow('other-account', 'v1', $this->window->startsAt, $this->window->expiresAt, $this->window->approvedAt);
        $otherDates = new ApprovedTransitionWindow($this->window->accountId, 'v1', $this->window->startsAt, $this->window->expiresAt->addDay(), $this->window->approvedAt);
        Mail::fake();
        Queue::fake();
        DB::enableQueryLog();
        DB::flushQueryLog();

        foreach ([
            app(TransitionNotificationPlanner::class),
            $this->plannerWithCurrentApproval(null),
            new TransitionNotificationPlanner($authority),
            $this->plannerWithCurrentApproval($otherAccount),
            $this->plannerWithCurrentApproval($otherDates),
        ] as $planner) {
            $this->assertSame([], $planner->plan($this->entitlement, $at, $this->window));
        }
        $this->assertSame([], $this->planner->plan($this->entitlement, $at, $otherAccount));

        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
    }

    public function test_planning_does_not_write_or_dispatch_and_applied_requires_matching_evidence(): void
    {
        $owner = User::factory()->create();
        $card = Card::factory()->for($owner)->create()->refresh();
        DB::table('card_retention_selections')->insert([
            'user_id' => $owner->id, 'card_id' => $card->id, 'slot' => 1,
        ]);
        $this->entitlement->user_id = $owner->id;
        $this->entitlement->save();
        $at = $this->window->expiresAt;
        $window = new ApprovedTransitionWindow($owner->id, 'v1', $this->window->startsAt, $at, $this->window->approvedAt);
        $this->planner = $this->plannerWithCurrentApproval($window);
        config(['transition-notifications.planning_enabled' => true, 'entitlements.enforcement_enabled' => false]);
        Mail::fake();
        Queue::fake();
        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->assertSame([], $this->planner->plan($this->entitlement, $at, $window));
        $wrong = new AppliedTransition('another-window', 'operation-1', $at);
        $this->assertSame([], $this->planner->plan($this->entitlement, $at, $window, applied: $wrong));
        $evidence = new AppliedTransition($window->fingerprint(), 'operation-1', $at);
        $result = $this->planner->plan($this->entitlement, $at, $window, applied: $evidence);
        $this->assertSame('planned', $result[$window->notificationId(TransitionMilestone::Applied)]['state']);
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();

        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
        $this->assertFalse(config('entitlements.enforcement_enabled'));
        $this->assertFalse($this->entitlement->isDirty());
        $this->assertSame($card->getRawOriginal(), $card->fresh()->getRawOriginal());
        $this->assertDatabaseHas('card_retention_selections', ['user_id' => $owner->id, 'card_id' => $card->id, 'slot' => 1]);
    }

    public function test_templates_render_utc_and_only_claim_completion_with_evidence(): void
    {
        config(['app.frontend_url' => 'https://preview.example.test']);
        $renderer = app(TransitionNotificationEmail::class);
        $at = $this->window->expiresAt;
        $reminder = $renderer->render(TransitionMilestone::SevenDays, $this->window, $at);
        $evidence = new AppliedTransition($this->window->fingerprint(), 'operation-1', $at);
        $applied = $renderer->render(TransitionMilestone::Applied, $this->window, $at, $evidence);

        foreach (['html', 'text'] as $format) {
            $this->assertStringContainsString('31 May 2030, 23:00:00 UTC', $reminder[$format]);
            $this->assertStringContainsString('https://preview.example.test/dashboard', $reminder[$format]);
            $this->assertStringNotContainsString('laravel.com/img/notification-logo', $reminder[$format]);
            $this->assertStringNotContainsString('Laravel. All rights reserved.', $reminder[$format]);
            $this->assertStringContainsString('does not mean that account restrictions have taken effect', $reminder[$format]);
            $this->assertStringContainsString('was completed on', $applied[$format]);
        }

        $this->expectException(InvalidArgumentException::class);
        $renderer->render(TransitionMilestone::Applied, $this->window, $at);
    }

    public function test_fixture_preview_is_local_only_and_does_not_dispatch(): void
    {
        Mail::fake();
        Queue::fake();

        $this->artisan('accounts:transition-email-preview transition_applied')->assertFailed()->run();
        $this->app['env'] = 'local';
        $this->artisan('accounts:transition-email-preview transition_applied')
            ->expectsOutputToContain('was completed on')
            ->assertSuccessful()->run();

        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
    }

    private function plannerWithCurrentApproval(?ApprovedTransitionWindow $approval): TransitionNotificationPlanner
    {
        $authority = $this->createStub(TransitionApprovalAuthority::class);
        $authority->method('currentActiveApproval')->willReturn($approval);

        return new TransitionNotificationPlanner($authority);
    }
}
