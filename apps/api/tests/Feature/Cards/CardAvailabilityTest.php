<?php

namespace Tests\Feature\Cards;

use App\Models\AccountEntitlement;
use App\Models\Card;
use App\Models\User;
use App\Services\CardAvailability;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class CardAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_archive_migrations_preserve_a_preexisting_published_card(): void
    {
        $archiveMigration = require database_path('migrations/2026_12_06_160001_add_archive_state_to_cards_table.php');
        $selectionMigration = require database_path('migrations/2026_12_06_160002_create_card_retention_selections_table.php');
        $selectionMigration->down();
        $archiveMigration->down();
        $card = Card::factory()->published()->create();

        $archiveMigration->up();
        $selectionMigration->up();

        $reloaded = $card->fresh();
        $this->assertNull($reloaded->archived_at);
        $this->assertTrue($reloaded->is_published);
        $this->assertSame($card->slug, $reloaded->slug);
        $this->assertDatabaseCount('card_retention_selections', 0);
    }

    public function test_archive_is_independent_of_publication_and_preserves_owner_access_and_data(): void
    {
        $card = Card::factory()->published()->create(['theme_settings' => ['mode' => 'dark', 'accent' => 'forest']]);
        $link = $card->links()->create(['type' => 'website', 'label' => 'Website', 'url' => 'https://example.com']);
        $asset = $card->assets()->create(['type' => 'avatar', 'storage_key' => 'avatars/archive.png', 'mime_type' => 'image/png', 'file_size' => 100]);
        $event = $card->events()->create(['event_type' => 'view']);
        $availability = app(CardAvailability::class);

        $card->refresh();
        $this->assertNull($card->archived_at);
        $availability->archive($card->user, $card->id);

        $this->assertFalse($availability->isPubliclyAvailable($card, CarbonImmutable::now('UTC')));
        $this->assertSame($card->getAttributes(), array_replace($card->fresh()->getAttributes(), ['archived_at' => null]));
        $this->assertModelExists($link);
        $this->assertModelExists($asset);
        $this->assertModelExists($event);
        $this->actingAs($card->user)->getJson('/api/v1/cards/'.$card->id)->assertOk();
        $this->actingAs(User::factory()->create())->getJson('/api/v1/cards/'.$card->id)->assertNotFound();
        $this->expectException(ModelNotFoundException::class);
        $availability->archive(User::factory()->create(), $card->id);
    }

    public function test_expiry_projection_and_reconciliation_share_selection_and_fallback(): void
    {
        config(['entitlements.enforcement_enabled' => true]);
        $expiry = CarbonImmutable::parse('2026-12-07T00:00:00Z');
        $this->travelTo($expiry->subSecond());
        $owner = User::factory()->create();
        $owner->accountEntitlement()->save((new AccountEntitlement)->forceFill([
            'coverage_starts_at' => $expiry->subMonth(), 'paid_through_at' => $expiry,
        ]));
        $availability = app(CardAvailability::class);
        $selected = Card::factory()->for($owner)->published()->create();
        $archivedSelection = Card::factory()->for($owner)->published()->create();
        $availability->saveSelection($owner, [$selected->id, $archivedSelection->id]);
        $availability->archive($owner, $archivedSelection->id);

        $date = $expiry->subDays(3);
        $tieFirst = Card::factory()->for($owner)->published()->create([
            'id' => '00000000-0000-4000-8000-000000000001', 'created_at' => $date,
        ]);
        $tieSecond = Card::factory()->for($owner)->published()->create([
            'id' => '00000000-0000-4000-8000-000000000002', 'created_at' => $date,
        ]);
        $newer = Card::factory()->for($owner)->published()->create(['created_at' => $date->addDay()]);
        $olderDraft = Card::factory()->for($owner)->create(['created_at' => $date->subDay()]);
        Card::factory()->for($owner)->count(4)->create();
        $this->assertTrue($availability->isPubliclyAvailable($tieSecond, $expiry->subMicrosecond()));

        $this->travelTo($expiry);
        $this->assertTrue($availability->isPubliclyAvailable($selected, $expiry));
        $this->assertTrue($availability->isPubliclyAvailable($tieFirst, $expiry));
        $this->assertFalse($availability->isPubliclyAvailable($tieSecond, $expiry));
        $this->assertFalse($availability->isPubliclyAvailable($newer, $expiry));
        $this->assertFalse($availability->isPubliclyAvailable($archivedSelection, $expiry));
        $this->assertSame(9, $owner->cards()->whereNull('archived_at')->count());

        $this->assertSame(7, $availability->reconcile($owner));
        $this->assertSame(10, $owner->cards()->count());
        $this->assertEqualsCanonicalizing([$selected->id, $tieFirst->id], $owner->cards()->whereNull('archived_at')->pluck('id')->all());
        $this->assertNotNull($olderDraft->fresh()->archived_at);
        $this->assertTrue($tieSecond->fresh()->is_published);
        $stamp = $tieSecond->fresh()->archived_at;
        $this->travelTo($expiry->addDay());
        $this->assertSame(0, $availability->reconcile($owner));
        $this->assertEquals($stamp, $tieSecond->fresh()->archived_at);

        $owner->accountEntitlement()->firstOrFail()->forceFill([
            'coverage_starts_at' => $expiry->addDay(), 'paid_through_at' => $expiry->addMonth(),
        ])->save();
        $this->assertSame(0, $availability->reconcile($owner));
        $this->assertSame(2, $owner->cards()->whereNull('archived_at')->count());
    }

    #[DataProvider('reconciliationWindows')]
    public function test_reconciliation_obeys_grace_notice_and_the_enforcement_flag(string $window, int $archived): void
    {
        config(['entitlements.enforcement_enabled' => $window !== 'disabled']);
        $boundary = CarbonImmutable::parse('2026-12-06T00:00:00Z');
        $at = $window === 'grace expiry' ? $boundary->addDays(7) : $boundary;
        $this->travelTo($at);
        $owner = User::factory()->create();
        Card::factory()->for($owner)->count(5)->published()->create();
        $state = match ($window) {
            'active grace', 'grace expiry' => [
                'coverage_starts_at' => $boundary->subMonth(), 'paid_through_at' => $boundary,
                'failed_renewal_at' => $boundary, 'grace_until_at' => $boundary->addDays(7),
            ],
            'active notice', 'notice expiry' => [
                'transition_starts_at' => $boundary->subDays(30),
                'transition_expires_at' => $window === 'active notice' ? $boundary->addSecond() : $boundary,
            ],
            default => [],
        };
        $owner->accountEntitlement()->save((new AccountEntitlement)->forceFill($state));

        $this->artisan('cards:reconcile-archives')->assertSuccessful();
        $this->assertSame($archived, $owner->cards()->whereNotNull('archived_at')->count());
        $this->assertSame(5, $owner->cards()->where('is_published', true)->count());
    }

    public static function reconciliationWindows(): array
    {
        return [
            'enforcement disabled' => ['disabled', 0],
            'grace starts' => ['active grace', 0],
            'grace expires' => ['grace expiry', 3],
            'notice active' => ['active notice', 0],
            'notice expires' => ['notice expiry', 3],
        ];
    }

    public function test_selection_rejects_foreign_or_duplicate_cards_and_deletion_cascades(): void
    {
        $owner = User::factory()->create();
        $cards = Card::factory()->for($owner)->count(2)->create();
        $foreign = Card::factory()->create();
        $availability = app(CardAvailability::class);
        $availability->saveSelection($owner, $cards->pluck('id')->all());

        foreach ([[$foreign->id], [$cards[0]->id, $cards[0]->id], ['invalid']] as $invalid) {
            try {
                $availability->saveSelection($owner, $invalid);
                $this->fail('The selection should have been rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('cards', $exception->errors());
            }
        }

        $this->assertDatabaseCount('card_retention_selections', 2);
        $this->actingAs($owner)->deleteJson('/api/v1/cards/'.$cards[0]->id)->assertNoContent();
        $this->assertDatabaseMissing('card_retention_selections', ['card_id' => $cards[0]->id]);
        $this->assertDatabaseHas('card_retention_selections', [
            'user_id' => $owner->id, 'card_id' => $cards[1]->id, 'slot' => 2,
        ]);
    }

    #[DataProvider('invalidSlots')]
    public function test_postgresql_enforces_retention_integrity(string $violation, string $constraint): void
    {
        $owner = User::factory()->create();
        $cards = Card::factory()->for($owner)->count(2)->create();
        $foreign = Card::factory()->create();
        app(CardAvailability::class)->saveSelection($owner, [$cards[0]->id]);
        $row = match ($violation) {
            'duplicate slot' => ['card_id' => $cards[1]->id, 'slot' => 1],
            'duplicate card' => ['card_id' => $cards[0]->id, 'slot' => 2],
            'foreign card' => ['card_id' => $foreign->id, 'slot' => 2],
            'invalid slot' => ['card_id' => $cards[1]->id, 'slot' => 3],
        };

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage($constraint);
        DB::transaction(fn () => DB::table('card_retention_selections')->insert($row + ['user_id' => $owner->id]));
    }

    public static function invalidSlots(): array
    {
        return [
            ['duplicate slot', 'card_retention_selections_pkey'],
            ['duplicate card', 'card_retention_selections_user_id_card_id_unique'],
            ['foreign card', 'card_retention_owner_fk'],
            ['invalid slot', 'card_retention_valid_slot'],
        ];
    }

    public function test_restore_and_swap_preserve_intent_and_total_quota(): void
    {
        $owner = User::factory()->create();
        $active = Card::factory()->for($owner)->published()->create();
        $draft = Card::factory()->for($owner)->create();
        $extra = Card::factory()->for($owner)->create();
        $availability = app(CardAvailability::class);
        $availability->archive($owner, $draft->id);
        $availability->archive($owner, $extra->id);
        $availability->restore($owner, $draft->id);
        $this->assertFalse($draft->fresh()->is_published);

        try {
            $availability->restore($owner, $extra->id);
            $this->fail('Restoration above capacity should be rejected.');
        } catch (ConflictHttpException) {
            $this->assertNotNull($extra->fresh()->archived_at);
        }
        $availability->swap($owner, $active->id, $extra->id);
        $this->assertTrue($active->fresh()->is_published);
        $this->assertNotNull($active->fresh()->archived_at);
        $this->assertNull($extra->fresh()->archived_at);
        $this->assertSame(3, $owner->cards()->count());

        config(['entitlements.enforcement_enabled' => true]);
        $this->actingAs($owner)->postJson('/api/v1/cards', ['slug' => 'blocked', 'display_name' => 'Blocked'])
            ->assertConflict()->assertJsonPath('code', 'card_quota_exceeded');

        $this->expectException(ModelNotFoundException::class);
        $availability->swap($owner, $extra->id, Card::factory()->create()->id);
    }

    public function test_failed_second_write_rolls_back_a_swap(): void
    {
        $owner = User::factory()->create();
        $active = Card::factory()->for($owner)->create();
        $archived = Card::factory()->for($owner)->create();
        $availability = app(CardAvailability::class);
        $availability->archive($owner, $archived->id);
        DB::statement("ALTER TABLE cards ADD CONSTRAINT test_force_swap_failure
            CHECK (id <> '{$archived->id}' OR archived_at IS NOT NULL)");

        try {
            $availability->swap($owner, $active->id, $archived->id);
            $this->fail('The second write should have failed.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('test_force_swap_failure', $exception->getMessage());
        }

        $this->assertNull($active->fresh()->archived_at);
        $this->assertNotNull($archived->fresh()->archived_at);
    }

    public function test_failed_second_selection_write_restores_the_previous_selection(): void
    {
        $owner = User::factory()->create();
        $cards = Card::factory()->for($owner)->count(3)->create();
        $availability = app(CardAvailability::class);
        $availability->saveSelection($owner, [$cards[0]->id]);
        DB::statement("ALTER TABLE card_retention_selections ADD CONSTRAINT test_force_selection_failure
            CHECK (card_id <> '{$cards[2]->id}')");

        try {
            $availability->saveSelection($owner, [$cards[1]->id, $cards[2]->id]);
            $this->fail('The second slot write should have failed.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('test_force_selection_failure', $exception->getMessage());
        }

        $this->assertDatabaseCount('card_retention_selections', 1);
        $this->assertDatabaseHas('card_retention_selections', ['user_id' => $owner->id, 'card_id' => $cards[0]->id, 'slot' => 1]);
    }
}
