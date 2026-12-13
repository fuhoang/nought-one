<?php

namespace Tests\Feature\Cards;

use App\Models\Card;
use App\Models\CardLink;
use App\Services\CardAnalytics;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CardAnalyticsConcurrencyTest extends TestCase
{
    // The writer needs to see committed card fixtures from a separate connection.
    use DatabaseMigrations;

    public function test_a_concurrent_click_is_counted_in_the_same_snapshot_for_both_breakdowns(): void
    {
        $at = CarbonImmutable::parse('2026-12-12 12:00:00', 'UTC');
        $card = Card::factory()->published()->create();
        $link = CardLink::factory()->for($card)->create();
        $reader = DB::connection();
        config(['database.connections.analytics_writer' => $reader->getConfig()]);
        $writer = DB::connection('analytics_writer');

        $inserted = false;
        DB::listen(function (QueryExecuted $query) use ($at, $card, $link, $reader, $writer, &$inserted): void {
            if ($inserted || $query->connection !== $reader || ! str_contains(strtolower($query->sql), 'date(created_at) as date')) {
                return;
            }

            // Commit a click after the report's first aggregate SELECT returns.
            $writer->table('card_events')->insert([
                'id' => (string) Str::uuid7(),
                'card_id' => $card->id,
                'card_link_id' => $link->id,
                'event_type' => 'link_click',
                'source' => 'web',
                'created_at' => $at->toDateTimeString(),
                'updated_at' => $at->toDateTimeString(),
            ]);
            $inserted = true;
        });

        try {
            $analytics = app(CardAnalytics::class);
            $report = $analytics->report($card, 7, $at, true);

            $this->assertTrue($inserted, 'The separate connection did not commit a click during reporting.');
            $this->assertSame(0, $report['totals']['link_clicks']);
            $this->assertSame(0, $report['daily'][6]['link_clicks']);
            $this->assertSame(0, $report['link_performance']['links'][0]['clicks']);

            $next = $analytics->report($card, 7, $at, true);
            $this->assertSame(1, $next['totals']['link_clicks']);
            $this->assertSame(1, $next['daily'][6]['link_clicks']);
            $this->assertSame(1, $next['link_performance']['links'][0]['clicks']);
        } finally {
            DB::purge('analytics_writer');
        }
    }
}
