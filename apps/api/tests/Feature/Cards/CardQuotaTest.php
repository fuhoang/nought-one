<?php

namespace Tests\Feature\Cards;

use App\Models\AccountEntitlement;
use App\Models\Card;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CardQuotaTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('planLimits')]
    public function test_enforced_quota_counts_every_card(bool $pro, int $limit): void
    {
        config(['entitlements.enforcement_enabled' => true]);
        $user = User::factory()->create();

        if ($pro) {
            $at = CarbonImmutable::now('UTC');
            $user->accountEntitlement()->save((new AccountEntitlement)->forceFill([
                'coverage_starts_at' => $at->subDay(),
                'paid_through_at' => $at->addDay(),
            ]));
        }

        $this->actingAs($user);
        for ($index = 1; $index <= $limit; $index++) {
            $this->postJson('/api/v1/cards', [
                'slug' => "card-{$index}", 'display_name' => 'Card', 'is_published' => $index === 1,
            ])->assertCreated();
        }

        $this->postJson('/api/v1/cards', ['slug' => 'over-limit', 'display_name' => 'Card'])
            ->assertConflict()->assertExactJson([
                'message' => 'You have reached your card limit.',
                'code' => 'card_quota_exceeded',
            ]);
        $this->assertSame($limit, $user->cards()->count());
    }

    public static function planLimits(): array
    {
        return ['free' => [false, 2], 'pro' => [true, 10]];
    }

    public function test_default_is_disabled_and_does_not_restrict_creation(): void
    {
        $this->assertFalse(config('entitlements.enforcement_enabled'));
        $user = User::factory()->create();
        Card::factory()->for($user)->count(2)->create();

        $this->actingAs($user)->postJson('/api/v1/cards', [
            'slug' => 'third-card', 'display_name' => 'Card',
        ])->assertCreated();
    }

    public function test_deleting_cards_only_frees_capacity_below_the_limit(): void
    {
        config(['entitlements.enforcement_enabled' => true]);
        $user = User::factory()->create();
        $cards = Card::factory()->for($user)->count(3)->create();
        $this->actingAs($user);
        $payload = ['slug' => 'replacement', 'display_name' => 'Card'];

        $this->postJson('/api/v1/cards', $payload)->assertConflict();
        $this->deleteJson('/api/v1/cards/'.$cards[0]->id)->assertNoContent();
        $this->postJson('/api/v1/cards', $payload)->assertConflict();
        $this->deleteJson('/api/v1/cards/'.$cards[1]->id)->assertNoContent();
        $this->postJson('/api/v1/cards', $payload)->assertCreated();
        $this->assertSame(2, $user->cards()->count());
    }

    #[DataProvider('coverageStates')]
    public function test_creation_uses_the_effective_entitlement_at_the_request_time(string $state, int $status): void
    {
        config(['entitlements.enforcement_enabled' => true]);
        $boundary = CarbonImmutable::parse('2026-12-06T00:00:00Z');
        $this->travelTo($state === 'grace expired' ? $boundary->addDays(7) : $boundary);
        $user = User::factory()->create();
        Card::factory()->for($user)->count(2)->create();

        $coverage = [
            'coverage_starts_at' => $boundary->subMonth(),
            'paid_through_at' => $boundary,
        ];
        $coverage += match ($state) {
            'grace', 'grace expired' => ['failed_renewal_at' => $boundary, 'grace_until_at' => $boundary->addDays(7)],
            'suspended' => ['suspended_at' => $boundary],
            'revoked' => ['revoked_at' => $boundary],
            default => [],
        };
        if (in_array($state, ['suspended', 'revoked'], true)) {
            $coverage['paid_through_at'] = $boundary->addDay();
        }
        $user->accountEntitlement()->save((new AccountEntitlement)->forceFill($coverage));

        $this->actingAs($user)->postJson('/api/v1/cards', [
            'slug' => 'boundary-card', 'display_name' => 'Card',
        ])->assertStatus($status);
        $this->assertSame($status === 201 ? 3 : 2, $user->cards()->count());
    }

    public static function coverageStates(): array
    {
        return [
            'exact coverage expiry' => ['expired', 409],
            'exact grace start' => ['grace', 201],
            'exact grace expiry' => ['grace expired', 409],
            'suspended' => ['suspended', 409],
            'revoked' => ['revoked', 409],
        ];
    }

    public function test_authentication_owner_validation_and_slug_validation_still_apply(): void
    {
        config(['entitlements.enforcement_enabled' => true]);
        $user = User::factory()->create();
        $otherCard = Card::factory()->create();
        Card::factory()->for($user)->count(2)->create();
        $payload = ['slug' => 'test-card', 'display_name' => 'Card'];

        $this->postJson('/api/v1/cards', $payload)->assertUnauthorized();
        $this->actingAs($user)->postJson('/api/v1/cards', $payload + ['user_id' => $otherCard->user_id])
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson('/api/v1/cards', ['slug' => $otherCard->slug, 'display_name' => 'Card'])
            ->assertUnprocessable()->assertJsonValidationErrors('slug');
        $this->postJson('/api/v1/cards', ['slug' => 'invalid slug'])->assertUnprocessable()
            ->assertJsonValidationErrors(['slug', 'display_name']);
        $this->assertSame(2, $user->cards()->count());
        $this->assertDatabaseMissing('cards', ['slug' => 'test-card']);
    }
}
