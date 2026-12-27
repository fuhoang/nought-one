<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_login(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('SecurePassword123!'),
        ]);

        $response = $this->postJson('/login', [
            'email' => $user->email,
            'password' => 'SecurePassword123!',
        ]);

        $response->assertOk()
            ->assertJsonPath('user.id', $user->id);

        $this->assertAuthenticatedAs($user);
    }

    public function test_invalid_password_is_rejected(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('SecurePassword123!'),
        ]);

        $response = $this->postJson('/login', [
            'email' => $user->email,
            'password' => 'WrongPassword123!',
        ]);

        $response->assertUnprocessable();

        $this->assertGuest();
    }

    public function test_unknown_email_is_rejected(): void
    {
        $response = $this->postJson('/login', [
            'email' => 'unknown@example.com',
            'password' => 'SecurePassword123!',
        ]);

        $response->assertUnprocessable();

        $this->assertGuest();
    }

    public function test_login_returns_429_across_ips_for_known_and_unknown_identifiers_until_the_window_expires(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['email' => 'owner@example.test']);

        foreach ([$user->email, 'unknown@example.test'] as $email) {
            for ($attempt = 1; $attempt <= 5; $attempt++) {
                $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$attempt])
                    ->postJson('/login', ['email' => strtoupper($email), 'password' => 'WrongPassword123!'])
                    ->assertUnprocessable()
                    ->assertExactJson(['message' => 'Invalid credentials.']);
            }

            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.6'])
                ->postJson('/login', ['email' => $email, 'password' => 'password'])
                ->assertTooManyRequests()
                ->assertHeader('Retry-After', '60')
                ->assertExactJson(['message' => 'Too many login attempts. Please try again later.']);
        }

        $this->assertGuest();
        $this->travel(61)->seconds();

        $this->postJson('/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        $this->assertAuthenticatedAs($user);
        $this->travelBack();
    }

    public function test_successful_login_clears_previous_account_failures(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $failedCredentials = ['email' => $user->email, 'password' => 'WrongPassword123!'];

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->postJson('/login', $failedCredentials)->assertUnprocessable();
        }

        $this->postJson('/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        $this->postJson('/logout')->assertOk();

        $this->postJson('/login', $failedCredentials)->assertUnprocessable();
        $this->postJson('/login', $failedCredentials)->assertUnprocessable();
        $this->assertGuest();
        $this->travelBack();
    }

    public function test_authenticated_user_can_access_profile(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->getJson('/api/v1/me');

        $response->assertOk()
            ->assertJsonPath('user.id', $user->id);
    }

    public function test_guest_cannot_access_profile(): void
    {
        $this->getJson('/api/v1/me')
            ->assertUnauthorized();
    }
}
