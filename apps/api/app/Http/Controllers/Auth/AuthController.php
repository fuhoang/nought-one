<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Throwable;

class AuthController extends Controller
{
    private const LOGIN_ACCOUNT_MAX_FAILURES = 5;

    private const LOGIN_ACCOUNT_WINDOW_SECONDS = 60;

    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['bail', 'required', 'string', 'max:150'],
            'email' => ['bail', 'required', 'string', 'max:255', 'email', 'unique:users,email'],
            'password' => [
                'bail',
                'required',
                'string',
                'max:4096',
                'confirmed',
                Password::min(12)->letters()->mixedCase()->numbers(),
            ],
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
        ]);

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('auth_version', (int) Auth::user()->auth_version);
        $request->session()->forget('password_hash_web');

        try {
            event(new Registered($user));
        } catch (Throwable $exception) {
            // Account creation succeeds even when email delivery is unavailable.
            report($exception);
        }

        return response()->json([
            'message' => 'Account created successfully.',
            'user' => $user->only('id', 'name', 'email'),
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['bail', 'required', 'string', 'max:255', 'email'],
            'password' => ['bail', 'required', 'string', 'max:4096'],
        ]);

        $identifier = Str::lower(trim($credentials['email']));
        $key = 'login-account:'.hash('sha256', $identifier);
        $cache = Cache::store('database');
        $limiter = new RateLimiter($cache);

        // Serialize the check and authentication so concurrent requests share the same failure budget.
        $response = $cache->lock($key.':lock', 30)->get(function () use ($request, $credentials, $key, $limiter): JsonResponse {
            if ($limiter->tooManyAttempts($key, self::LOGIN_ACCOUNT_MAX_FAILURES)) {
                return $this->loginThrottled(max(1, $limiter->availableIn($key)));
            }

            if (! Auth::attempt($credentials)) {
                $limiter->hit($key, self::LOGIN_ACCOUNT_WINDOW_SECONDS);

                return response()->json(['message' => 'Invalid credentials.'], 422);
            }

            $limiter->clear($key);

            $request->session()->regenerate();
            $request->session()->put('auth_version', (int) Auth::user()->auth_version);
            $request->session()->forget('password_hash_web');

            return response()->json([
                'message' => 'Logged in successfully.',
                'user' => Auth::user()->only('id', 'name', 'email'),
            ]);
        });

        return $response === false ? $this->loginThrottled(1) : $response;
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'message' => 'Logged out successfully.',
        ]);
    }

    private function loginThrottled(int $retryAfter): JsonResponse
    {
        return response()->json([
            'message' => 'Too many login attempts. Please try again later.',
        ], 429, ['Retry-After' => (string) $retryAfter]);
    }
}
