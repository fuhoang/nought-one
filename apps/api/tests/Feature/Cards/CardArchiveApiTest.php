<?php

namespace Tests\Feature\Cards;

use App\Models\AccountEntitlement;
use App\Models\Card;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CardArchiveApiTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('flags')]
    public function test_archive_and_restore_preserve_card_and_publication_intent(bool $enforcement, bool $published): void
    {
        config(['entitlements.enforcement_enabled' => $enforcement]);
        $owner = User::factory()->create();
        $card = Card::factory()->for($owner)->create(['is_published' => $published]);
        $path = '/api/v1/cards/'.$card->id;
        $public = '/api/v1/public/cards/'.$card->slug;
        $this->actingAs($owner);

        $timestamp = $this->putJson($path.'/archive', ['archived_at' => '2000-01-01'])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.effective_archived', true)->assertJsonPath('data.is_published', $published)
            ->json('data.archived_at');
        $this->assertNotNull($timestamp);
        $this->travel(1)->seconds();
        $this->putJson($path.'/archive')->assertOk()->assertJsonPath('data.archived_at', $timestamp);
        $this->getJson($public)->assertNotFound();
        $this->getJson($path)->assertOk();
        $this->patchJson($path, ['display_name' => 'Updated while archived'])->assertOk();

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->deleteJson($path.'/archive')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('data.archived_at', null)->assertJsonPath('data.effective_archived', false)
                ->assertJsonPath('data.is_published', $published)->assertJsonPath('data.display_name', 'Updated while archived');
        }
        $this->getJson($public)->assertStatus($published ? 200 : 404);
        $this->assertSame(1, $owner->cards()->count());
    }

    public static function flags(): array
    {
        return [[false, true], [true, true], [false, false], [true, false]];
    }

    #[DataProvider('flags')]
    public function test_restore_capacity_is_applied_only_when_enforced(bool $enforcement, bool $pro): void
    {
        config(['entitlements.enforcement_enabled' => $enforcement]);
        $owner = User::factory()->create();
        if ($pro) {
            $owner->accountEntitlement()->save((new AccountEntitlement)->forceFill([
                'coverage_starts_at' => now()->subDay(), 'paid_through_at' => now()->addDay(),
            ]));
        }
        $active = Card::factory()->for($owner)->count($pro ? 10 : 2)->create();
        $archive = Card::factory()->for($owner)->create(['archived_at' => now()]);
        $this->actingAs($owner)->deleteJson('/api/v1/cards/'.$active[0]->id.'/archive')->assertOk();
        $response = $this->deleteJson('/api/v1/cards/'.$archive->id.'/archive')
            ->assertStatus($enforcement ? 409 : 200)->assertHeader('Cache-Control', 'no-store, private');

        if ($enforcement) {
            $response->assertJsonPath('code', 'restore_capacity_exceeded');
            $this->assertNotNull($archive->refresh()->archived_at);
            $this->putJson('/api/v1/cards/'.$active[0]->id.'/archive')->assertOk();
            $this->deleteJson('/api/v1/cards/'.$archive->id.'/archive')->assertOk();
        }
        $this->assertNull($archive->refresh()->archived_at);
        $this->assertSame(($pro ? 10 : 2) + 1, $owner->cards()->count());
    }

    public function test_transition_protects_current_cards_without_expanding_restore_capacity(): void
    {
        config(['entitlements.enforcement_enabled' => true]);
        $end = CarbonImmutable::parse('2026-12-08T12:00:00Z');
        $this->travelTo($end->subSecond());
        $owner = User::factory()->create();
        $owner->accountEntitlement()->save((new AccountEntitlement)->forceFill([
            'transition_starts_at' => $end->subDays(30), 'transition_expires_at' => $end,
        ]));
        $cards = Card::factory()->for($owner)->count(5)->create();
        $this->actingAs($owner)->putJson('/api/v1/cards/'.$cards[0]->id.'/archive')->assertOk();
        $this->assertSame(4, $owner->cards()->whereNull('archived_at')->count());
        $this->deleteJson('/api/v1/cards/'.$cards[0]->id.'/archive')->assertConflict();
        $this->travelTo($end);
        $effective = $owner->cards()->whereNull('archived_at')->orderBy('created_at')->orderBy('id')->get()->last();
        $this->getJson('/api/v1/cards/'.$effective->id)->assertJsonPath('data.effective_archived', true)
            ->assertJsonPath('data.archived_at', null);
        $this->deleteJson('/api/v1/cards/'.$effective->id.'/archive')->assertConflict();
        $this->assertSame(4, $owner->cards()->whereNull('archived_at')->count());
        $this->putJson('/api/v1/cards/'.$cards[0]->id.'/archive')->assertOk();
        $this->assertSame(2, $owner->cards()->whereNull('archived_at')->count());
    }

    public function test_restore_during_transition_with_headroom_or_disabled_enforcement(): void
    {
        config(['entitlements.enforcement_enabled' => true]);
        $owner = User::factory()->create();
        $start = CarbonImmutable::now('UTC')->subDay();
        $owner->accountEntitlement()->save((new AccountEntitlement)->forceFill([
            'transition_starts_at' => $start, 'transition_expires_at' => $start->addDays(30),
        ]));
        Card::factory()->for($owner)->create();
        $archives = Card::factory()->for($owner)->count(2)->create(['archived_at' => now()]);
        $this->actingAs($owner)->deleteJson('/api/v1/cards/'.$archives[0]->id.'/archive')->assertOk();
        $path = '/api/v1/cards/'.$archives[1]->id.'/archive';
        $this->deleteJson($path)->assertConflict();
        config(['entitlements.enforcement_enabled' => false]);
        $this->deleteJson($path)->assertOk();
        $this->assertSame(3, $owner->cards()->whereNull('archived_at')->count());
    }

    #[DataProvider('methods')]
    public function test_authentication_and_non_disclosing_not_found(string $method): void
    {
        $foreign = Card::factory()->create();
        $path = '/api/v1/cards/'.$foreign->id.'/archive';
        $this->json($method, $path)->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');

        $owner = User::factory()->create(['auth_version' => 1]);
        $this->actingAs($owner, 'web');
        $foreignResponse = $this->json($method, $path)->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
        $this->json($method, '/api/v1/cards/'.Str::uuid().'/archive')
            ->assertNotFound()->assertExactJson($foreignResponse->json());
        $this->json($method, '/api/v1/cards/invalid/archive')->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');

        $owned = Card::factory()->for($owner)->create();
        $this->withSession(['auth_version' => 0])->withHeader('Origin', config('app.frontend_url'))
            ->json($method, '/api/v1/cards/'.$owned->id.'/archive')->assertUnauthorized()
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public static function methods(): array
    {
        return [['PUT'], ['DELETE']];
    }

    #[DataProvider('methods')]
    public function test_stateful_requests_require_csrf(string $method): void
    {
        $owner = User::factory()->create();
        $card = Card::factory()->for($owner)->create();
        // Laravel skips CSRF in the test environment; enable the normal session path.
        $this->app['env'] = 'local';
        $this->actingAs($owner, 'web')->withHeader('Origin', 'http://localhost:3000')
            ->withSession(['_token' => 'archive-test-token']);
        $path = '/api/v1/cards/'.$card->id.'/archive';
        $this->json($method, $path)->assertStatus(419)->assertHeader('Cache-Control', 'no-store, private');
        $this->withHeader('X-CSRF-TOKEN', 'archive-test-token')->json($method, $path)->assertOk();
    }

    #[DataProvider('coverageCases')]
    public function test_restore_resolves_exact_coverage_boundary(string $state, bool $canRestore): void
    {
        config(['entitlements.enforcement_enabled' => true]);
        $paidThrough = CarbonImmutable::parse('2026-12-08T12:00:00Z');
        $graceEnd = $paidThrough->addDays(7);
        $at = match ($state) {
            'paid', 'suspended', 'revoked' => $paidThrough->subSecond(),
            'grace' => $graceEnd->subSecond(),
            'grace expired' => $graceEnd,
            default => $paidThrough,
        };
        $this->travelTo($at);
        $owner = User::factory()->create();
        $owner->accountEntitlement()->save((new AccountEntitlement)->forceFill([
            'coverage_starts_at' => $paidThrough->subMonth(),
            'paid_through_at' => $paidThrough,
            'failed_renewal_at' => str_starts_with($state, 'grace') ? $paidThrough : null,
            'grace_until_at' => str_starts_with($state, 'grace') ? $graceEnd : null,
            'suspended_at' => $state === 'suspended' ? $at : null,
            'revoked_at' => $state === 'revoked' ? $at : null,
        ]));
        Card::factory()->for($owner)->count(2)->create();
        $archive = Card::factory()->for($owner)->create(['archived_at' => $at]);
        $this->actingAs($owner)->deleteJson('/api/v1/cards/'.$archive->id.'/archive')
            ->assertStatus($canRestore ? 200 : 409);
        $this->assertSame($canRestore, $archive->refresh()->archived_at === null);
    }

    public static function coverageCases(): array
    {
        return [
            'paid' => ['paid', true],
            'exact expiry' => ['expired', false],
            'grace' => ['grace', true],
            'exact grace expiry' => ['grace expired', false],
            'suspended' => ['suspended', false],
            'revoked' => ['revoked', false],
        ];
    }
}
