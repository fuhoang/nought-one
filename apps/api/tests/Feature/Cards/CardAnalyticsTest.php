<?php

namespace Tests\Feature\Cards;

use App\Models\Card;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CardAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_report_includes_today_and_zero_fills_seven_utc_days_for_unpublished_cards(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-26 12:00:00', 'UTC'));
        $card = Card::factory()->create();
        $this->event($card, 'view', '2026-11-19 23:59:59');
        $this->event($card, 'view', '2026-11-20 00:00:00');
        $this->event($card, 'view', '2026-11-26 00:00:00');
        $this->event($card, 'link_click', '2026-11-26 10:00:00');
        $this->event($card, 'unknown', '2026-11-26 10:00:00');
        $this->event($card, 'view', '2026-11-27 00:00:00');
        $other = Card::factory()->create();
        $this->event($other, 'view', '2026-11-26 10:00:00');
        $response = $this->actingAs($card->user)->getJson('/api/v1/cards/'.$card->id.'/analytics')
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.period', ['days' => 7, 'timezone' => 'UTC', 'from' => '2026-11-20', 'to' => '2026-11-26'])
            ->assertJsonPath('data.totals', ['views' => 2, 'link_clicks' => 1])
            ->assertJsonCount(7, 'data.daily')
            ->assertJsonPath('data.daily.0', ['date' => '2026-11-20', 'views' => 1, 'link_clicks' => 0])
            ->assertJsonPath('data.daily.1', ['date' => '2026-11-21', 'views' => 0, 'link_clicks' => 0])
            ->assertJsonPath('data.daily.6', ['date' => '2026-11-26', 'views' => 1, 'link_clicks' => 1]);
        $this->assertSame(['card_id', 'period', 'totals', 'daily'], array_keys($response->json('data')));
    }

    public function test_thirty_day_report_uses_utc_at_month_boundary_even_when_local_time_is_previous_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-01 00:30:00', 'UTC')->setTimezone('America/Los_Angeles'));
        $card = Card::factory()->published()->create();
        $this->event($card, 'view', '2026-01-30 23:59:59');
        $this->event($card, 'view', '2026-01-31 00:00:00');
        $this->actingAs($card->user)->getJson('/api/v1/cards/'.$card->id.'/analytics?days=30')
            ->assertOk()->assertJsonPath('data.period.from', '2026-01-31')
            ->assertJsonPath('data.period.to', '2026-03-01')->assertJsonCount(30, 'data.daily')
            ->assertJsonPath('data.totals', ['views' => 1, 'link_clicks' => 0]);
    }

    public function test_empty_report_returns_zero_totals_and_thirty_dates(): void
    {
        $card = Card::factory()->create();
        $response = $this->actingAs($card->user)->getJson('/api/v1/cards/'.$card->id.'/analytics?days=30')
            ->assertOk()->assertJsonCount(30, 'data.daily')->assertJsonPath('data.totals', ['views' => 0, 'link_clicks' => 0]);
        foreach ($response->json('data.daily') as $day) {
            $this->assertSame(0, $day['views']);
            $this->assertSame(0, $day['link_clicks']);
        }
    }

    public function test_guests_other_owners_and_deleted_cards_cannot_read_reports(): void
    {
        $card = Card::factory()->create();
        $url = '/api/v1/cards/'.$card->id.'/analytics';
        $this->getJson($url)->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs(User::factory()->create())->getJson($url)->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs($card->user);
        $card->delete();
        $this->getJson($url)->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
    }

    #[TestWith(['0'])]
    #[TestWith(['8'])]
    #[TestWith(['31'])]
    #[TestWith(['-7'])]
    #[TestWith(['7.5'])]
    #[TestWith([''])]
    #[TestWith(['x'])]
    public function test_invalid_periods_are_rejected(string $days): void
    {
        $card = Card::factory()->create();
        $this->actingAs($card->user)->getJson('/api/v1/cards/'.$card->id.'/analytics?days='.$days)
            ->assertUnprocessable()->assertJsonValidationErrors('days')->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_revoked_session_cannot_read_analytics(): void
    {
        $card = Card::factory()->create();
        $card->user->forceFill(['auth_version' => 1])->save();
        $this->actingAs($card->user, 'web')->withSession(['auth_version' => 0])
            ->withHeader('Origin', 'http://localhost:3000')
            ->getJson('/api/v1/cards/'.$card->id.'/analytics')
            ->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
    }

    private function event(Card $card, string $type, string $date): void
    {
        $event = $card->events()->make(['event_type' => $type]);
        $event->created_at = $date;
        $event->save();
    }
}
