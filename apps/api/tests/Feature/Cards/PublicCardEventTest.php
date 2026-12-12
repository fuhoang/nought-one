<?php

namespace Tests\Feature\Cards;

use App\Models\Card;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PublicCardEventTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cors.allowed_origins' => ['http://localhost:3000']]);
        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_views_and_visible_link_clicks_store_only_server_controlled_event_data(): void
    {
        $this->travelTo(now()->startOfSecond());
        $card = Card::factory()->published()->create();
        $card->links()->create(['type' => 'website', 'label' => 'Example', 'url' => 'https://example.com', 'is_visible' => true]);
        foreach (['view', 'link_click', 'view'] as $type) {
            $this->postJson($this->endpoint($card), ['event_type' => $type])->assertNoContent()->assertHeader('Cache-Control', 'no-store, private');
        }
        $this->assertDatabaseCount('card_events', 3);
        $this->assertSame(['view', 'link_click', 'view'], $card->events()->orderBy('id')->pluck('event_type')->all());
        foreach ($card->events()->get() as $event) {
            $this->assertSame('web', $event->source);
            $this->assertTrue($event->created_at->equalTo(now()));
            $this->assertSame(['id', 'card_id', 'event_type', 'source', 'created_at', 'updated_at', 'card_link_id'], array_keys($event->getAttributes()));
            $this->assertNull($event->card_link_id);
        }
    }

    public function test_drafts_unpublished_deleted_and_missing_cards_do_not_collect_events(): void
    {
        $card = Card::factory()->create();
        $this->postJson($this->endpoint($card), ['event_type' => 'view'])->assertNotFound();
        $card->update(['is_published' => true]);
        $this->postJson($this->endpoint($card), ['event_type' => 'view'])->assertNoContent();
        $card->update(['is_published' => false]);
        $this->postJson($this->endpoint($card), ['event_type' => 'view'])->assertNotFound();
        $this->assertDatabaseCount('card_events', 1);
        $card->delete();
        $this->postJson($this->endpoint($card), ['event_type' => 'view'])->assertNotFound();
        $this->postJson('/api/v1/public/cards/missing/events', ['event_type' => 'view'])->assertNotFound();
        $this->assertDatabaseCount('card_events', 0);
    }

    public function test_slug_changes_keep_events_on_the_same_card_and_reject_the_old_slug(): void
    {
        $card = Card::factory()->published()->create(['slug' => 'old-name']);
        $this->postJson($this->endpoint($card), ['event_type' => 'view'])->assertNoContent();
        $card->update(['slug' => 'new-name']);
        $this->postJson('/api/v1/public/cards/old-name/events', ['event_type' => 'view'])->assertNotFound();
        $this->postJson($this->endpoint($card), ['event_type' => 'view'])->assertNoContent();
        $this->assertSame(2, $card->events()->count());
    }

    public function test_cards_without_visible_links_cannot_collect_clicks(): void
    {
        $card = Card::factory()->published()->create();
        $this->postJson($this->endpoint($card), ['event_type' => 'link_click'])->assertUnprocessable();
        $card->links()->create(['type' => 'website', 'label' => 'Hidden', 'url' => 'https://example.com', 'is_visible' => false]);
        $this->postJson($this->endpoint($card), ['event_type' => 'link_click'])->assertUnprocessable();
        $this->assertDatabaseCount('card_events', 0);
    }

    #[TestWith([[]])]
    #[TestWith([['event_type' => 'download']])]
    #[TestWith([['event_type' => ['view']]])]
    #[TestWith([['event_type' => null]])]
    public function test_invalid_event_types_are_rejected(array $payload): void
    {
        $card = Card::factory()->published()->create();
        $this->postJson($this->endpoint($card), $payload)->assertUnprocessable()->assertJsonValidationErrors('event_type');
        $this->assertDatabaseCount('card_events', 0);
    }

    public function test_extra_identifiers_timestamps_and_personal_data_are_rejected(): void
    {
        $card = Card::factory()->published()->create();
        $this->postJson($this->endpoint($card), ['event_type' => 'view', 'card_id' => $card->id, 'source' => 'qr', 'created_at' => '2000-01-01', 'ip' => '192.0.2.1'])
            ->assertUnprocessable()->assertJsonValidationErrors('payload')->assertJsonPath('errors.payload.0', 'Only event_type and link_id may be supplied.');
        $this->assertDatabaseCount('card_events', 0);
    }

    public function test_collection_requires_an_allowed_origin_json_and_small_payload(): void
    {
        $card = Card::factory()->published()->create();
        $this->flushHeaders()->postJson($this->endpoint($card), ['event_type' => 'view'])->assertForbidden();
        $this->withHeader('Origin', 'https://attacker.example')->postJson($this->endpoint($card), ['event_type' => 'view'])->assertForbidden();
        $this->withHeader('Origin', 'http://localhost:3000')->post($this->endpoint($card), ['event_type' => 'view'])->assertStatus(415);
        $this->postJson($this->endpoint($card), ['event_type' => str_repeat('x', 1025)])->assertStatus(413);
        $this->assertDatabaseCount('card_events', 0);
    }

    public function test_collection_never_starts_a_session_even_with_first_party_origin_and_cookies(): void
    {
        $card = Card::factory()->published()->create();
        config(['session.driver' => 'database']);
        $this->app['env'] = 'local';
        $sessions = DB::table('sessions')->count();
        $response = $this->withCookie(config('session.cookie'), 'ignored-session')
            ->postJson($this->endpoint($card), ['event_type' => 'view'])->assertNoContent();
        $this->assertSame([], $response->headers->getCookies());
        $this->assertFalse(app('request')->hasSession());
        $this->assertSame($sessions, DB::table('sessions')->count());
        Route::post('/api/analytics-csrf-probe', fn () => response()->noContent())->middleware('api');
        $this->postJson('/api/analytics-csrf-probe')->assertStatus(419);
    }

    public function test_per_card_limit_expires_and_does_not_block_other_cards(): void
    {
        $this->travelTo(now()->startOfSecond());
        config(['analytics.rate_limits.per_card_ip' => 1]);
        $card = Card::factory()->published()->create();
        $other = Card::factory()->published()->create();
        $this->postJson($this->endpoint($card), ['event_type' => 'view'])->assertNoContent();
        $this->postJson($this->endpoint($card), ['event_type' => 'view'])->assertTooManyRequests()->assertHeader('Retry-After');
        $this->postJson($this->endpoint($other), ['event_type' => 'view'])->assertNoContent();
        $this->travel(61)->seconds();
        $this->postJson($this->endpoint($card), ['event_type' => 'view'])->assertNoContent();
        $this->assertDatabaseCount('card_events', 3);
    }

    public function test_global_ip_limit_covers_multiple_cards_and_does_not_trust_spoofed_forwarding(): void
    {
        config(['analytics.rate_limits.per_ip' => 1]);
        $card = Card::factory()->published()->create();
        $other = Card::factory()->published()->create();
        $this->postJson($this->endpoint($card), ['event_type' => 'view'])->assertNoContent();
        $this->withHeader('X-Forwarded-For', '198.51.100.99')->postJson($this->endpoint($other), ['event_type' => 'view'])->assertTooManyRequests();
        $this->assertDatabaseCount('card_events', 1);
    }

    public function test_public_reads_do_not_collect_events(): void
    {
        $card = Card::factory()->published()->create();
        $this->getJson('/api/v1/public/cards/'.$card->slug)->assertOk();
        $this->assertDatabaseCount('card_events', 0);
    }

    public function test_owner_visits_count_without_authentication_affecting_collection(): void
    {
        $card = Card::factory()->published()->create();
        $this->actingAs($card->user)->postJson($this->endpoint($card), ['event_type' => 'view'])->assertNoContent();
        $this->assertSame(1, $card->events()->count());
    }

    public function test_configured_proxy_resolves_distinct_client_addresses_for_throttling(): void
    {
        TrustProxies::at(['127.0.0.1']);
        config(['analytics.rate_limits.per_ip' => 1]);
        $card = Card::factory()->published()->create();
        $this->withHeader('X-Forwarded-For', '192.0.2.1')->postJson($this->endpoint($card), ['event_type' => 'view'])->assertNoContent();
        $this->withHeader('X-Forwarded-For', '192.0.2.2')->postJson($this->endpoint($card), ['event_type' => 'view'])->assertNoContent();
        $this->withHeader('X-Forwarded-For', '192.0.2.1')->postJson($this->endpoint($card), ['event_type' => 'view'])->assertTooManyRequests();
        $this->assertDatabaseCount('card_events', 2);
    }

    private function endpoint(Card $card): string
    {
        return '/api/v1/public/cards/'.$card->slug.'/events';
    }
}
