<?php

namespace Tests\Feature\Auth;

use App\Models\Card;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApiGuestAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('acceptHeaders')]
    public function test_private_card_requests_require_authentication_regardless_of_accept(?string $accept): void
    {
        $card = Card::factory()->create(['display_name' => 'Private card name']);
        $path = '/api/v1/cards/'.$card->id;
        $headers = $accept === null ? [] : ['Accept' => $accept];

        $this->get($path, $headers)
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson(['message' => 'Unauthenticated.']);
        $this->patch($path, ['display_name' => 'Unauthorized change'], $headers)
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson(['message' => 'Unauthenticated.']);

        $this->assertSame('Private card name', $card->refresh()->display_name);
    }

    public static function acceptHeaders(): array
    {
        return [
            'absent' => [null],
            'wildcard' => ['*/*'],
            'JSON' => ['application/json'],
            'HTML' => ['text/html'],
        ];
    }

    public function test_wallet_download_preserves_the_html_sign_in_error(): void
    {
        $card = Card::factory()->create();

        $this->post('/api/v1/cards/'.$card->id.'/wallet/apple', [], ['Accept' => 'text/html'])
            ->assertUnauthorized()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Sign in to nought.one')
            ->assertDontSee($card->display_name);
    }
}
