<?php

namespace Tests\Feature\Cards;

use App\Models\AccountEntitlement;
use App\Models\Card;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CardManagementApiTest extends TestCase
{
    use RefreshDatabase;

    private const SWAP = '/api/v1/cards/swap';

    private const RETENTION = '/api/v1/me/retention-selections';

    private const PRIVATE_CACHE = 'no-store, private';

    #[DataProvider('swapLimits')]
    public function test_swap_capacity_and_archive_state(bool $enforce, bool $pro, int $count, bool $transition, bool $allowed): void
    {
        config(['entitlements.enforcement_enabled' => $enforce]);
        $owner = User::factory()->create();
        $this->setCoverage($owner, $pro ? 'paid' : 'free', $transition ? 'active' : null);
        $active = Card::factory()->for($owner)->count($count)->create();
        $incoming = Card::factory()->for($owner)->create(['archived_at' => now()]);
        $outgoing = $active->first();
        $payload = $this->swapPayload($outgoing, $incoming);
        $response = $this->actingAs($owner)->postJson(self::SWAP, $payload)
            ->assertHeader('Cache-Control', self::PRIVATE_CACHE);

        if ($allowed) {
            $response->assertOk()->assertJsonPath('data.archived_card.id', $outgoing->id)
                ->assertJsonPath('data.archived_card.effective_archived', true)
                ->assertJsonPath('data.restored_card.id', $incoming->id)
                ->assertJsonPath('data.restored_card.archived_at', null)
                ->assertJsonPath('data.restored_card.effective_archived', false)
                ->assertJsonPath('data.restored_card.is_published', false);
            $this->assertNotNull($outgoing->refresh()->archived_at);
            $this->assertNull($incoming->refresh()->archived_at);
            $this->postJson(self::SWAP, $payload)->assertConflict()
                ->assertJsonPath('code', 'swap_state_conflict')->assertHeader('Cache-Control', self::PRIVATE_CACHE);
        } else {
            $response->assertConflict()->assertJsonPath('code', 'swap_capacity_exceeded');
            $this->assertNull($outgoing->refresh()->archived_at);
            $this->assertNotNull($incoming->refresh()->archived_at);
        }

        $this->assertSame($count, $owner->cards()->whereNull('archived_at')->count());
        $this->assertSame($count + 1, $owner->cards()->count());
    }

    public static function swapLimits(): array
    {
        return [
            'Free below' => [true, false, 1, false, true],
            'Free at' => [true, false, 2, false, true],
            'Pro below' => [true, true, 9, false, true],
            'Pro at' => [true, true, 10, false, true],
            'unenforced Free above' => [false, false, 3, false, true],
            'unenforced Pro above' => [false, true, 11, false, true],
            'transition Free above' => [true, false, 5, true, false],
            'transition Pro above' => [true, true, 11, true, false],
            'transition Free at' => [true, false, 2, true, true],
        ];
    }

    #[DataProvider('eligibilityWindows')]
    public function test_retention_gate_and_swap_use_the_same_fresh_entitlement_window(string $coverage, ?string $transition, bool $enforce, bool $canUpdate, bool $reconciles): void
    {
        config(['entitlements.enforcement_enabled' => $enforce]);
        $owner = User::factory()->create();
        $this->setCoverage($owner, $coverage, $transition);
        $this->actingAs($owner);
        $this->getJson(self::RETENTION)->assertOk()->assertHeader('Cache-Control', self::PRIVATE_CACHE)
            ->assertJsonPath('data', ['can_update' => $canUpdate, 'max_selections' => 2, 'selections' => []]);
        $response = $this->replace([], [])->assertHeader('Cache-Control', self::PRIVATE_CACHE);
        if ($canUpdate) {
            $response->assertOk();
        } else {
            $response->assertForbidden()->assertJsonPath('code', 'retention_selection_unavailable');
        }

        $kept = Card::factory()->for($owner)->published()->count(2)->create();
        $excess = Card::factory()->for($owner)->create();
        $this->getJson('/api/v1/cards/'.$excess->id)->assertJsonPath('data.effective_archived', $reconciles)
            ->assertJsonPath('data.archived_at', null);
        $swap = $this->postJson(self::SWAP, $this->swapPayload($kept[0], $excess));
        if ($reconciles) {
            $swap->assertOk();
            $this->assertNull($excess->refresh()->archived_at);
            $this->assertNotNull($kept[0]->refresh()->archived_at);
        } else {
            $swap->assertConflict()->assertJsonPath('code', 'swap_state_conflict');
            $this->assertSame(3, $owner->cards()->whereNull('archived_at')->count());
        }
    }

    public static function eligibilityWindows(): array
    {
        return [
            'paid' => ['paid', null, true, true, false],
            'renewal grace' => ['grace', null, true, true, false],
            'exact paid expiry' => ['expired', null, true, false, true],
            'exact grace expiry' => ['grace expired', null, true, false, true],
            'free' => ['free', null, true, false, true],
            'transition' => ['free', 'active', true, true, false],
            'transition exact expiry' => ['free', 'expired', true, false, true],
            'suspended' => ['suspended', null, true, false, true],
            'revoked' => ['revoked', null, true, false, true],
            'suspended with transition' => ['suspended', 'active', true, true, false],
            'revoked with transition' => ['revoked', 'active', true, true, false],
            'Pro with expired transition' => ['paid', 'expired', true, true, false],
            'enforcement off' => ['paid', 'active', false, false, false],
        ];
    }

    public function test_swap_resolves_ownership_before_state_and_normalizes_input(): void
    {
        $owner = User::factory()->create();
        $active = Card::factory()->for($owner)->create();
        $archived = Card::factory()->for($owner)->create(['archived_at' => now()]);
        $foreign = Card::factory()->create();
        $missing = (string) Str::uuid();
        $this->actingAs($owner);
        foreach ([[], ['archive_card_id' => ['bad']], ['archive_card_id' => 'bad', 'restore_card_id' => $archived->id],
            ['archive_card_id' => $active->id, 'restore_card_id' => strtoupper($active->id)]] as $invalid) {
            $this->postJson(self::SWAP, $invalid)->assertUnprocessable()->assertHeader('Cache-Control', self::PRIVATE_CACHE);
        }
        foreach ([[$missing, $archived->id], [$archived->id, $missing], [$foreign->id, $archived->id],
            [$archived->id, $foreign->id], [$foreign->id, Card::factory()->create()->id]] as [$outgoing, $incoming]) {
            $this->postJson(self::SWAP, ['archive_card_id' => $outgoing, 'restore_card_id' => $incoming])
                ->assertNotFound()->assertExactJson(['message' => 'Not Found.'])->assertHeader('Cache-Control', self::PRIVATE_CACHE);
        }
        $this->postJson(self::SWAP, $this->swapPayload($archived, $active))
            ->assertConflict()->assertJsonPath('code', 'swap_state_conflict');
        $another = Card::factory()->for($owner)->create();
        $this->postJson(self::SWAP, $this->swapPayload($active, $another))
            ->assertConflict()->assertJsonPath('code', 'swap_state_conflict');
        $this->postJson(self::SWAP, ['archive_card_id' => strtoupper($active->id), 'restore_card_id' => strtoupper($archived->id)])
            ->assertOk();
    }

    public function test_preferences_preserve_explicit_slots_and_archived_choices(): void
    {
        config(['entitlements.enforcement_enabled' => true]);
        $owner = User::factory()->create();
        $this->setCoverage($owner, 'paid');
        $published = Card::factory()->for($owner)->published()->create();
        $draft = Card::factory()->for($owner)->create();
        $other = Card::factory()->create();
        DB::table('card_retention_selections')->insert($this->pair(1, $other) + ['user_id' => $other->user_id]);
        $this->actingAs($owner)->getJson(self::RETENTION)->assertJsonCount(0, 'data.selections');

        $slotTwo = $this->pair(2, $draft);
        $slotOne = $this->pair(1, $published);
        $this->replace([], [$slotTwo])->assertOk()->assertJsonPath('data.selections', [$slotTwo + ['eligible' => true]]);
        $this->replace([$slotTwo], [$slotTwo, $slotOne])->assertOk()->assertJsonPath('data.selections.0.slot', 1);
        $this->replace([$slotTwo, ['slot' => 1, 'card_id' => strtoupper($published->id)]], [$slotOne, $slotTwo])
            ->assertOk()->assertJsonCount(2, 'data.selections');

        $this->putJson('/api/v1/cards/'.$draft->id.'/archive')->assertOk();
        $this->replace([$slotOne, $slotTwo], [$slotTwo, $slotOne])->assertOk()
            ->assertJsonPath('data.selections.1.eligible', false);
        $this->replace([$slotOne, $slotTwo], [$slotTwo])->assertOk()
            ->assertJsonPath('data.selections', [$slotTwo + ['eligible' => false]]);
        $this->replace([$slotTwo], [$this->pair(1, $draft)])->assertUnprocessable();
        $this->replace([], [$slotOne])->assertConflict()->assertExactJson([
            'message' => 'Your retention selections have changed.', 'code' => 'retention_selection_conflict',
        ])->assertHeader('Cache-Control', self::PRIVATE_CACHE);

        $this->postJson(self::SWAP, $this->swapPayload($published, $draft))->assertOk();
        $this->getJson(self::RETENTION)->assertJsonPath('data.selections', [$slotTwo + ['eligible' => true]]);
        $moved = $this->pair(1, $draft);
        $this->replace([$slotTwo], [$moved])->assertOk()->assertJsonPath('data.selections.0.slot', 1);
        $this->deleteJson('/api/v1/cards/'.$draft->id)->assertNoContent();
        $this->replace([$moved], [$slotOne])->assertConflict();
        $this->deleteJson('/api/v1/cards/'.$published->id.'/archive')->assertOk();
        $this->replace([], [$slotOne])->assertOk();
        $this->replace([$slotOne], [])->assertOk()->assertJsonCount(0, 'data.selections');
    }

    public function test_retention_validation_is_strict_and_does_not_disclose_foreign_cards(): void
    {
        config(['entitlements.enforcement_enabled' => true]);
        $owner = User::factory()->create();
        $this->setCoverage($owner, 'paid');
        $card = Card::factory()->for($owner)->create();
        $archive = Card::factory()->for($owner)->create(['archived_at' => now()]);
        $foreign = Card::factory()->create();
        $this->actingAs($owner);
        $slot = $this->pair(1, $card);
        $this->putJson(self::RETENTION, [])->assertUnprocessable();
        foreach ([
            [$slot, $slot], [$slot, $this->pair(1, $archive)],
            [$slot, ['slot' => 2, 'card_id' => strtoupper($card->id)]],
            [$slot, ['slot' => 2, 'card_id' => [$card->id]]],
            [['slot' => '1', 'card_id' => $card->id]], [['slot' => 3, 'card_id' => $card->id]],
            [['slot' => 1]], [$slot + ['eligible' => true]], [$slot, $slot, $slot],
            (object) [], (object) ['0' => $slot], 'invalid',
        ] as $invalid) {
            foreach (['selections', 'expected_selections'] as $field) {
                $this->putJson(self::RETENTION, array_replace(['selections' => [], 'expected_selections' => []], [$field => $invalid]))
                    ->assertUnprocessable()->assertHeader('Cache-Control', self::PRIVATE_CACHE);
            }
        }
        $invalidCard = $this->replace([], [$this->pair(1, $archive)])->assertUnprocessable()->json();
        $this->replace([], [$this->pair(1, $foreign)])->assertUnprocessable()->assertExactJson($invalidCard);
        $this->replace([], [['slot' => 1, 'card_id' => (string) Str::uuid()]])->assertUnprocessable()->assertExactJson($invalidCard);
        $this->assertDatabaseCount('card_retention_selections', 0);
    }

    public function test_reconciliation_rolls_back_on_rejection_and_cannot_be_changed_after_expiry(): void
    {
        config(['entitlements.enforcement_enabled' => true]);
        $owner = User::factory()->create();
        $this->setCoverage($owner, 'expired');
        $active = Card::factory()->for($owner)->published()->count(2)->create();
        $excess = Card::factory()->for($owner)->create();
        $archived = Card::factory()->for($owner)->create(['archived_at' => now()]);
        $this->actingAs($owner)->postJson(self::SWAP, $this->swapPayload($excess, $archived))
            ->assertConflict()->assertJsonPath('code', 'swap_state_conflict');
        $this->replace([], [$this->pair(1, $excess)])->assertForbidden();
        $this->getJson(self::RETENTION)->assertJsonPath('data.can_update', false);
        $this->assertNull($excess->refresh()->archived_at);
        $this->assertDatabaseCount('card_retention_selections', 0);

        // An accepted swap commits reconciliation, while the exchange itself is count-neutral.
        $this->postJson(self::SWAP, $this->swapPayload($active[0], $archived))->assertOk();
        $this->assertNotNull($excess->refresh()->archived_at);
        $this->assertSame(2, $owner->cards()->whereNull('archived_at')->count());
    }

    public function test_eligible_owner_cannot_select_an_effectively_archived_card(): void
    {
        config(['entitlements.enforcement_enabled' => true]);
        $owner = User::factory()->create();
        $this->setCoverage($owner, 'paid');
        Card::factory()->for($owner)->published()->count(10)->create();
        $excess = Card::factory()->for($owner)->create();
        $this->actingAs($owner)->replace([], [$this->pair(2, $excess)])->assertUnprocessable();
        $this->assertNull($excess->refresh()->archived_at);
        $this->assertDatabaseCount('card_retention_selections', 0);
    }

    public function test_customer_mutations_roll_back_a_failed_second_write(): void
    {
        config(['entitlements.enforcement_enabled' => true, 'app.debug' => false]);
        $owner = User::factory()->create();
        $this->setCoverage($owner, 'paid');
        $active = Card::factory()->for($owner)->count(2)->create();
        $archived = Card::factory()->for($owner)->create(['archived_at' => now()]);
        $previous = $this->pair(1, $active[0]);
        $this->actingAs($owner)->replace([], [$previous])->assertOk();
        DB::statement("ALTER TABLE cards ADD CONSTRAINT test_customer_restore_failure
            CHECK (id <> '{$archived->id}' OR archived_at IS NOT NULL)");
        DB::statement("ALTER TABLE card_retention_selections ADD CONSTRAINT test_customer_slot_failure
            CHECK (card_id <> '{$active[1]->id}')");

        $this->postJson(self::SWAP, $this->swapPayload($active[0], $archived))
            ->assertServerError()->assertHeader('Cache-Control', self::PRIVATE_CACHE);
        $this->replace([$previous], [$previous, $this->pair(2, $active[1])])
            ->assertServerError()->assertHeader('Cache-Control', self::PRIVATE_CACHE);

        $this->assertNull($active[0]->refresh()->archived_at);
        $this->assertNotNull($archived->refresh()->archived_at);
        $this->getJson(self::RETENTION)->assertJsonPath('data.selections', [$previous + ['eligible' => true]]);
    }

    #[DataProvider('privateEndpoints')]
    public function test_routes_require_current_session_and_csrf(string $method, string $path): void
    {
        $this->json($method, $path)->assertUnauthorized()->assertHeader('Cache-Control', self::PRIVATE_CACHE);
        $owner = User::factory()->create(['auth_version' => 1]);
        $this->actingAs($owner, 'web')->withHeader('Origin', 'http://localhost:3000')
            ->withSession(['auth_version' => 0, '_token' => 'management-token']);
        if ($method !== 'GET') {
            $this->app['env'] = 'local';
            $this->json($method, $path)->assertStatus(419)->assertHeader('Cache-Control', self::PRIVATE_CACHE);
            $this->withHeader('X-CSRF-TOKEN', 'management-token');
        }
        $this->json($method, $path)->assertUnauthorized()->assertHeader('Cache-Control', self::PRIVATE_CACHE);
    }

    public static function privateEndpoints(): array
    {
        return [['POST', self::SWAP], ['GET', self::RETENTION], ['PUT', self::RETENTION]];
    }

    private function setCoverage(User $owner, string $mode, ?string $transition = null): void
    {
        $end = CarbonImmutable::parse('2026-12-08T12:00:00Z');
        $graceEnd = $end->addDays(7);
        $at = match ($mode) {
            'paid', 'suspended', 'revoked' => $end->subSecond(),
            'grace' => $graceEnd->subSecond(),
            'grace expired' => $graceEnd,
            default => $end,
        };
        $this->travelTo($at);
        $coverage = $mode === 'free' ? [] : [
            'coverage_starts_at' => $end->subMonth(),
            'paid_through_at' => $end,
            'failed_renewal_at' => str_starts_with($mode, 'grace') ? $end : null,
            'grace_until_at' => str_starts_with($mode, 'grace') ? $graceEnd : null,
            'suspended_at' => $mode === 'suspended' ? $at : null,
            'revoked_at' => $mode === 'revoked' ? $at : null,
        ];
        if ($transition !== null) {
            $coverage['transition_starts_at'] = $at->subDay();
            $coverage['transition_expires_at'] = $transition === 'expired' ? $at : $at->addDays(29);
        }
        if ($coverage !== []) {
            $owner->accountEntitlement()->save((new AccountEntitlement)->forceFill($coverage));
        }
    }

    private function pair(int $slot, Card $card): array
    {
        return ['slot' => $slot, 'card_id' => $card->id];
    }

    private function swapPayload(Card $outgoing, Card $incoming): array
    {
        return ['archive_card_id' => $outgoing->id, 'restore_card_id' => $incoming->id];
    }

    private function replace(array $expected, array $desired): TestResponse
    {
        return $this->putJson(self::RETENTION, ['expected_selections' => $expected, 'selections' => $desired]);
    }
}
