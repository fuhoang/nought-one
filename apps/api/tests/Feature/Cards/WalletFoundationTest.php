<?php

namespace Tests\Feature\Cards;

use App\Models\Card;
use App\Models\User;
use App\Services\PrepareWalletCard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class WalletFoundationTest extends TestCase
{
    use RefreshDatabase;

    private const PROVIDERS = '/api/v1/wallet/providers';

    public function test_provider_availability_requires_a_current_authenticated_session(): void
    {
        $this->getJson(self::PROVIDERS)->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');

        $user = User::factory()->create(['auth_version' => 1]);
        $this->actingAs($user, 'web')->withSession(['auth_version' => 0])
            ->withHeader('Origin', config('app.frontend_url'))
            ->getJson(self::PROVIDERS)->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_provider_availability_is_false_by_default_and_with_incomplete_configuration(): void
    {
        $this->actingAs(User::factory()->create())
            ->getJson(self::PROVIDERS)->assertOk()->assertExactJson(['apple' => false])
            ->assertHeader('Cache-Control', 'no-store, private');

        config(['wallet.apple.enabled' => true, 'wallet.apple.pass_type_identifier' => null]);
        $this->getJson(self::PROVIDERS)->assertOk()->assertExactJson(['apple' => false]);
    }

    public function test_issue_hides_disabled_unpublished_and_other_owners_cards(): void
    {
        $card = Card::factory()->published()->create();
        $url = '/api/v1/cards/'.$card->id.'/wallet/apple';
        $this->withHeader('Origin', 'http://localhost:3000')
            ->postJson($url)->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs($card->user, 'web')->postJson($url)->assertNotFound();
        config(['wallet.apple.enabled' => true]);
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::factory()->create(), 'web')->postJson($url)->assertNotFound();
        $card->update(['is_published' => false]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($card->user, 'web')->postJson($url)->assertNotFound();
        $card->update(['is_published' => true]);
        $this->postJson($url)->assertServiceUnavailable()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_issuance_rejects_a_revoked_session_and_a_deleted_card(): void
    {
        $card = Card::factory()->published()->create();
        $card->user->forceFill(['auth_version' => 1])->save();
        $url = '/api/v1/cards/'.$card->id.'/wallet/apple';
        $this->withHeader('Origin', 'http://localhost:3000')
            ->actingAs($card->user, 'web')->withSession(['auth_version' => 0]);

        $this->postJson($url)->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertGuest('web');

        $card->delete();
        $this->app['auth']->forgetGuards();
        $this->actingAs($card->user, 'web')->withSession(['auth_version' => 1])
            ->postJson($url)->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_issuance_rate_limit_is_shared_across_cards_but_not_across_owners(): void
    {
        $card = Card::factory()->published()->create();
        $secondCard = Card::factory()->for($card->user)->published()->create();
        $otherCard = Card::factory()->published()->create();
        config(['wallet.apple.enabled' => true]);
        $this->withHeader('Origin', 'http://localhost:3000')->actingAs($card->user, 'web');

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/cards/'.$card->id.'/wallet/apple')->assertServiceUnavailable();
        }

        $this->post('/api/v1/cards/'.$secondCard->id.'/wallet/apple', [], ['Accept' => 'text/html'])
            ->assertTooManyRequests()->assertHeader('Retry-After')
            ->assertHeader('Cache-Control', 'no-store, private')->assertSee('Too many download attempts.');

        $this->app['auth']->forgetGuards();
        $this->actingAs($otherCard->user, 'web')
            ->postJson('/api/v1/cards/'.$otherCard->id.'/wallet/apple')->assertServiceUnavailable();
    }

    public function test_wallet_data_only_contains_allowed_fields_and_uses_the_identity_bound_resolver(): void
    {
        $card = Card::factory()->published()->create([
            'display_name' => 'Alex Morgan',
            'job_title' => null,
            'company' => 'Studio Morgan',
            'phone' => '+44 20 7946 0958',
            'email' => 'alex@example.com',
        ]);
        $this->actingAs($card->user);
        config(['app.frontend_url' => 'https://staging.nought.one/']);

        $originalKeys = getenv('WALLET_QR_KEYS');
        $originalActive = getenv('WALLET_QR_ACTIVE_KEY_ID');
        try {
            putenv('WALLET_QR_KEYS='.json_encode(['1' => base64_encode(random_bytes(32))], JSON_THROW_ON_ERROR));
            putenv('WALLET_QR_ACTIVE_KEY_ID=1');

            $data = app(PrepareWalletCard::class)($card);
            $this->assertSame([
                'cardId' => $card->id,
                'displayName' => 'Alex Morgan',
                'jobTitle' => null,
                'company' => 'Studio Morgan',
                'qrUrl' => $data->qrUrl,
            ], get_object_vars($data));
            $this->assertStringStartsWith('https://staging.nought.one/w/', $data->qrUrl);
            $token = basename($data->qrUrl);
            $this->getJson('/api/v1/public/wallet/qr', ['X-Wallet-QR' => $token])
                ->assertOk()->assertExactJson(['slug' => $card->slug]);
        } finally {
            putenv($originalKeys === false ? 'WALLET_QR_KEYS' : 'WALLET_QR_KEYS='.$originalKeys);
            putenv($originalActive === false ? 'WALLET_QR_ACTIVE_KEY_ID' : 'WALLET_QR_ACTIVE_KEY_ID='.$originalActive);
        }
    }

    public function test_another_owner_cannot_prepare_wallet_data(): void
    {
        $card = Card::factory()->published()->create();
        $this->actingAs(User::factory()->create());

        $this->expectException(AuthorizationException::class);
        app(PrepareWalletCard::class)($card);
    }

    public function test_owner_cannot_prepare_an_unpublished_card(): void
    {
        $card = Card::factory()->create(['is_published' => false]);
        $this->actingAs($card->user);

        $this->expectException(NotFoundHttpException::class);
        app(PrepareWalletCard::class)($card);
    }
}
