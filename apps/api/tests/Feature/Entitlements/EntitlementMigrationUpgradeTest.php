<?php

namespace Tests\Feature\Entitlements;

use App\Models\Card;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EntitlementMigrationUpgradeTest extends TestCase
{
    use RefreshDatabase;

    public function test_adding_the_foundation_preserves_existing_over_limit_accounts_and_card_data(): void
    {
        // PostgreSQL DDL is transactional. Rebuild the old schema inside this test's
        // disposable database transaction so fixtures really predate the new columns.
        $migrations = [
            require database_path('migrations/2026_12_06_155841_create_account_entitlements_table.php'),
            require database_path('migrations/2026_12_06_160001_add_archive_state_to_cards_table.php'),
            require database_path('migrations/2026_12_06_160002_create_card_retention_selections_table.php'),
        ];
        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }

        $owner = User::factory()->create();
        $published = Card::factory()->for($owner)->published()->create([
            'slug' => 'existing-published-card',
            'template_key' => 'centered',
            'theme_settings' => ['mode' => 'dark', 'accent' => 'forest'],
        ]);
        Card::factory()->for($owner)->count(2)->create();
        $published->links()->create(['type' => 'website', 'label' => 'Portfolio', 'url' => 'https://example.com']);
        $published->assets()->create([
            'type' => 'avatar', 'disk' => 'card_assets', 'storage_key' => 'fixtures/avatar.png',
            'mime_type' => 'image/png', 'file_size' => 128,
        ]);
        $published->events()->create(['event_type' => 'view', 'source' => 'web']);

        $tables = ['users', 'cards', 'card_links', 'card_assets', 'card_events'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->all();
        }

        foreach ($migrations as $migration) {
            $migration->up();
        }

        foreach ($tables as $table) {
            $rows = DB::table($table)->orderBy('id')->get()->all();
            if ($table === 'cards') {
                foreach ($rows as $row) {
                    $this->assertNull($row->archived_at);
                    unset($row->archived_at);
                }
            }

            $this->assertEquals($before[$table], $rows, "The {$table} rows changed during migration.");
        }
        $this->assertSame(3, $owner->cards()->count());
        $this->assertDatabaseCount('account_entitlements', 0);
        $this->assertDatabaseCount('card_retention_selections', 0);

        $this->actingAs($owner);
        $this->getJson('/api/v1/me/entitlements')->assertOk()
            ->assertJsonPath('data.plan', 'free')
            ->assertJsonPath('data.enforcement_enabled', false)
            ->assertJsonPath('data.transition.status', 'none')
            ->assertJsonPath('data.cards.total', 3)
            ->assertJsonPath('data.cards.archived', 0)
            ->assertJsonPath('data.cards.can_create', true);
        $this->getJson('/api/v1/public/cards/'.$published->slug)->assertOk()
            ->assertJsonPath('data.template_key', 'centered')
            ->assertJsonPath('data.theme_settings', ['mode' => 'dark', 'accent' => 'forest']);
        $this->postJson('/api/v1/cards', ['slug' => 'post-upgrade-card', 'display_name' => 'Post-upgrade card'])
            ->assertCreated();
    }
}
