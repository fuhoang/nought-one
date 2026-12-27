<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthInputBoundsTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('emailEndpoints')]
    public function test_oversized_unicode_email_returns_only_the_length_error(string $endpoint): void
    {
        Notification::fake();
        $payload = $this->validInput();
        $payload['email'] = 'person@'.str_repeat('é', 256).'.example';

        $response = $this->postJson($endpoint, $payload);

        $response->assertUnprocessable()->assertJsonPath('errors.email', [
            __('validation.max.string', ['attribute' => 'email', 'max' => 255]),
        ]);
        $this->assertGuest();
        Notification::assertNothingSent();
    }

    #[DataProvider('passwordEndpoints')]
    public function test_oversized_password_returns_422_before_confirmation(string $endpoint): void
    {
        $payload = $this->validInput();
        $payload['password'] = str_repeat('a', 4097);

        $response = $this->postJson($endpoint, $payload);

        $response->assertUnprocessable()->assertJsonPath('errors.password', [
            __('validation.max.string', ['attribute' => 'password', 'max' => 4096]),
        ]);
        $this->assertGuest();
    }

    public static function emailEndpoints(): array
    {
        return self::passwordEndpoints() + ['forgot password' => ['/forgot-password']];
    }

    public static function passwordEndpoints(): array
    {
        return [
            'register' => ['/register'],
            'login' => ['/login'],
            'reset password' => ['/reset-password'],
        ];
    }

    private function validInput(): array
    {
        return [
            'name' => 'Test User',
            'email' => 'person@example.test',
            'password' => 'SecurePassword123!',
            'password_confirmation' => 'SecurePassword123!',
            'token' => 'synthetic-reset-token',
        ];
    }
}
