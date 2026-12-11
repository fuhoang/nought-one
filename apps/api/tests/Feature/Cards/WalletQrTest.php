<?php

namespace Tests\Feature\Cards;

use App\Models\Card;
use App\Models\CardEvent;
use App\Services\CardAvailability;
use App\Services\WalletQrToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WalletQrTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/v1/public/wallet/qr';

    /** @var array<string, string|false> */
    private array $originalEnvironment = [];

    public function test_wallet_identity_routes_and_pass_issuance_reject_archived_cards(): void
    {
        $card = Card::factory()->published()->create();
        $headers = ['X-Wallet-QR' => app(WalletQrToken::class)->encode($card->id, $card->slug)];
        app(CardAvailability::class)->archive($card->user, $card->id);

        $this->getJson(self::PATH, $headers)->assertNotFound()->assertExactJson(['message' => 'Card unavailable.']);
        $this->getJson(self::PATH.'/'.$card->slug, $headers)->assertNotFound();
        config(['wallet.apple.enabled' => true]);
        $this->actingAs($card->user, 'web')->withSession(['auth_version' => 0])
            ->withHeader('Origin', 'https://staging.nought.one')
            ->postJson('/api/v1/cards/'.$card->id.'/wallet/apple')->assertNotFound()
            ->assertJsonPath('message', 'Card unavailable.');

        app(CardAvailability::class)->restore($card->user, $card->id);
        $this->getJson(self::PATH, $headers)->assertOk();
        $this->getJson(self::PATH.'/'.$card->slug, $headers)->assertOk();
    }

    public function test_swap_changes_wallet_destination_and_pass_availability(): void
    {
        $outgoing = Card::factory()->published()->create();
        $incoming = Card::factory()->for($outgoing->user)->published()->create(['archived_at' => now()]);
        $tokens = app(WalletQrToken::class);
        $outgoingHeaders = ['X-Wallet-QR' => $tokens->encode($outgoing->id, $outgoing->slug)];
        $incomingHeaders = ['X-Wallet-QR' => $tokens->encode($incoming->id, $incoming->slug)];
        $this->getJson(self::PATH, $outgoingHeaders)->assertOk();
        $this->getJson(self::PATH, $incomingHeaders)->assertNotFound();

        $this->actingAs($outgoing->user, 'web')->postJson('/api/v1/cards/swap', [
            'archive_card_id' => $outgoing->id, 'restore_card_id' => $incoming->id,
        ])->assertOk();
        $this->getJson(self::PATH.'/'.$outgoing->slug, $outgoingHeaders)->assertNotFound();
        $this->getJson(self::PATH.'/'.$incoming->slug, $incomingHeaders)->assertOk();
        $this->getJson(self::PATH, $incomingHeaders)->assertOk();
        config(['wallet.apple.enabled' => true]);
        $this->withSession(['auth_version' => 0])->withHeader('Origin', 'https://staging.nought.one')
            ->postJson('/api/v1/cards/'.$outgoing->id.'/wallet/apple')->assertNotFound()
            ->assertJsonPath('message', 'Card unavailable.');
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['WALLET_QR_ACTIVE_KEY_ID', 'WALLET_QR_KEYS'] as $name) {
            $this->originalEnvironment[$name] = getenv($name);
        }

        $this->setKeys([1 => base64_encode(random_bytes(32))], 1);
        config(['app.frontend_url' => 'https://staging.nought.one', 'sanctum.stateful' => ['staging.nought.one']]);
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnvironment as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }

        parent::tearDown();
    }

    public function test_resolver_is_stateless_and_destination_reads_the_same_published_card(): void
    {
        $card = Card::factory()->published()->create(['slug' => str_repeat('a', 100)]);
        $token = app(WalletQrToken::class)->encode($card->id, $card->slug);
        $this->assertSame(211, strlen($token));
        $this->assertStringNotContainsString($card->id, $token);
        $this->assertNotSame($token, app(WalletQrToken::class)->encode($card->id, $card->slug));

        $this->getJson(self::PATH, ['X-Wallet-QR' => $token, 'Origin' => 'https://staging.nought.one'])
            ->assertOk()->assertExactJson(['slug' => $card->slug])
            ->assertHeaderMissing('Set-Cookie')
            ->assertHeader('Cache-Control', 'no-store, private');

        $card->update(['display_name' => 'Updated name']);
        $this->getJson(self::PATH.'/'.$card->slug, ['X-Wallet-QR' => $token])
            ->assertOk()->assertJsonPath('data.display_name', 'Updated name')
            ->assertJsonMissingPath('data.id');
        $this->assertSame(0, CardEvent::query()->count());
    }

    public function test_destination_rejects_slug_reassignment_after_entry_resolution(): void
    {
        $card = Card::factory()->published()->create(['slug' => 'original-slug']);
        $token = app(WalletQrToken::class)->encode($card->id, $card->slug);
        $headers = ['X-Wallet-QR' => $token];

        $this->getJson(self::PATH, $headers)->assertOk();
        $card->update(['slug' => 'different-slug']);
        Card::factory()->published()->create(['slug' => 'original-slug']);
        $this->getJson(self::PATH.'/original-slug', $headers)->assertNotFound()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson(self::PATH.'/different-slug', $headers)->assertNotFound();
        $this->getJson(self::PATH, $headers)->assertNotFound();
    }

    public function test_unpublished_and_deleted_cards_are_unavailable_but_republication_works(): void
    {
        $card = Card::factory()->create();
        $headers = ['X-Wallet-QR' => app(WalletQrToken::class)->encode($card->id, $card->slug)];

        $this->getJson(self::PATH, $headers)->assertNotFound();
        $card->update(['is_published' => true]);
        $this->getJson(self::PATH, $headers)->assertOk();
        $card->update(['is_published' => false]);
        $this->getJson(self::PATH, $headers)->assertNotFound();
        $card->update(['is_published' => true]);
        $this->getJson(self::PATH, $headers)->assertOk();
        $card->delete();
        $this->getJson(self::PATH, $headers)->assertNotFound();
    }

    public function test_tokens_require_authentic_bytes_a_known_version_and_the_current_origin(): void
    {
        $card = Card::factory()->published()->create();
        $token = app(WalletQrToken::class)->encode($card->id, $card->slug);
        $tampered = substr_replace($token, $token[40] === 'A' ? 'B' : 'A', 40, 1);
        foreach (['', 'not-a-token', $tampered, $token.'=', 'B'.substr($token, 1), 'AA'.substr($token, 2)] as $invalid) {
            $this->getJson(self::PATH, ['X-Wallet-QR' => $invalid])->assertNotFound();
        }

        config(['app.frontend_url' => 'https://nought.one']);
        $this->getJson(self::PATH, ['X-Wallet-QR' => $token])->assertNotFound();
    }

    public function test_rotation_retains_old_tokens_until_their_key_is_removed(): void
    {
        $card = Card::factory()->published()->create();
        $tokens = app(WalletQrToken::class);
        $previous = $tokens->encode($card->id, $card->slug);
        $keys = json_decode(getenv('WALLET_QR_KEYS'), true);
        $keys[2] = base64_encode(random_bytes(32));
        $this->setKeys($keys, 2);
        $current = $tokens->encode($card->id, $card->slug);
        $this->getJson(self::PATH, ['X-Wallet-QR' => $previous])->assertOk();
        unset($keys[1]);
        $this->setKeys($keys, 2);
        $this->getJson(self::PATH, ['X-Wallet-QR' => $previous])->assertNotFound();
        $this->getJson(self::PATH, ['X-Wallet-QR' => $current])->assertOk();

        putenv('WALLET_QR_KEYS=invalid');
        $this->getJson(self::PATH, ['X-Wallet-QR' => $current])
            ->assertServiceUnavailable()->assertExactJson(['message' => 'Wallet QR is temporarily unavailable.']);
    }

    /** @param array<int, string> $keys */
    private function setKeys(array $keys, int $active): void
    {
        putenv('WALLET_QR_KEYS='.json_encode((object) $keys, JSON_THROW_ON_ERROR));
        putenv('WALLET_QR_ACTIVE_KEY_ID='.$active);
    }
}
