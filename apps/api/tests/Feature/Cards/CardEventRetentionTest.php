<?php

namespace Tests\Feature\Cards;

use App\Models\Card;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CardEventRetentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_cleanup_retains_full_thirty_day_window_and_batches_expired_events(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-26 15:00:00', 'UTC'));
        $card = Card::factory()->create();
        foreach (['2026-10-27 23:59:59', '2026-10-01 00:00:00', '2026-10-28 00:00:00', '2026-11-26 00:00:00'] as $date) {
            $event = $card->events()->make(['event_type' => 'view']);
            $event->created_at = $date;
            $event->save();
        }
        $this->artisan('analytics:cleanup --batch-size=1')->assertSuccessful();
        $this->assertSame(['2026-10-28 00:00:00', '2026-11-26 00:00:00'], $card->events()->orderBy('created_at')->pluck('created_at')->map(fn ($date) => $date->format('Y-m-d H:i:s'))->all());
        $this->artisan('analytics:cleanup')->assertSuccessful();
        $this->assertDatabaseCount('card_events', 2);
    }

    public function test_only_expired_analytics_cache_rows_are_physically_removed(): void
    {
        $this->freezeTime();
        foreach (['analytics-events:expired' => now()->timestamp, 'analytics-events:active' => now()->timestamp + 60, 'other-expired' => now()->timestamp - 100] as $key => $expiration) {
            DB::table('cache')->insert(['key' => $key, 'value' => 'i:1;', 'expiration' => $expiration]);
        }
        $this->artisan('analytics:cleanup --batch-size=1')->assertSuccessful();
        $this->assertDatabaseMissing('cache', ['key' => 'analytics-events:expired']);
        $this->assertDatabaseHas('cache', ['key' => 'analytics-events:active']);
        $this->assertDatabaseHas('cache', ['key' => 'other-expired']);
    }

    public function test_dry_run_does_not_delete_and_batch_budget_is_resumable(): void
    {
        $card = Card::factory()->create();
        for ($i = 0; $i < 3; $i++) {
            $event = $card->events()->make(['event_type' => 'view']);
            $event->created_at = now()->subDays(40);
            $event->save();
        }
        $this->artisan('analytics:cleanup --dry-run')->assertSuccessful();
        $this->assertDatabaseCount('card_events', 3);
        $this->artisan('analytics:cleanup --batch-size=1 --max-batches=1')->assertFailed();
        $this->assertDatabaseCount('card_events', 2);
        $this->artisan('analytics:cleanup --batch-size=1')->assertSuccessful();
        $this->assertDatabaseCount('card_events', 0);
    }

    public function test_real_collector_rate_limit_rows_expire_and_are_cleaned_without_raw_addresses(): void
    {
        $this->freezeTime();
        $card = Card::factory()->published()->create();
        config(['cors.allowed_origins' => ['http://localhost:3000']]);
        $this->withHeader('Origin', 'http://localhost:3000')
            ->postJson('/api/v1/public/cards/'.$card->slug.'/events', ['event_type' => 'view'])->assertNoContent();
        $rows = DB::table('cache')->where('key', 'like', 'analytics-events:%')->get();
        $this->assertCount(4, $rows);
        foreach ($rows as $row) {
            $this->assertStringNotContainsString('127.0.0.1', $row->key);
            $this->assertStringNotContainsString('127.0.0.1', $row->value);
        }
        $this->artisan('analytics:cleanup')->assertSuccessful();
        $this->assertSame(4, DB::table('cache')->where('key', 'like', 'analytics-events:%')->count());
        $this->travel(61)->seconds();
        $this->artisan('analytics:cleanup')->assertSuccessful();
        $this->assertSame(0, DB::table('cache')->where('key', 'like', 'analytics-events:%')->count());
        $this->assertSame(1, $card->events()->count());
    }

    public function test_invalid_cleanup_options_fail_without_deleting_events(): void
    {
        $card = Card::factory()->create();
        $card->events()->create(['event_type' => 'view']);
        $this->artisan('analytics:cleanup --batch-size=0')->assertFailed();
        $this->artisan('analytics:cleanup --max-batches=1001')->assertFailed();
        $this->assertDatabaseCount('card_events', 1);
    }
}
