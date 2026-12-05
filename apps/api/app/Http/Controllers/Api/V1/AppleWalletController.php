<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Card;
use App\Services\ApplePassBuilder;
use App\Services\OpenSslApplePassSigner;
use App\Services\PrepareWalletCard;
use App\Services\WalletQrToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use SodiumException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AppleWalletController
{
    private const NO_STORE = ['Cache-Control' => 'private, no-store'];

    public function __construct(
        private readonly OpenSslApplePassSigner $signer,
        private readonly WalletQrToken $tokens,
    ) {}

    public function providers(): JsonResponse
    {
        return response()->json([
            'apple' => $this->enabled() && $this->ready(),
        ], headers: self::NO_STORE);
    }

    public function formToken(Request $request): JsonResponse
    {
        abort_unless($request->hasSession(), 401);
        $origin = $request->header('Origin');
        abort_unless(
            $origin === null
                ? $request->header('Sec-Fetch-Site') === 'same-origin'
                : in_array($origin, config('cors.allowed_origins'), true),
            403,
        );
        abort_unless($this->enabled(), 404);
        abort_unless($this->ready(), 503, 'Apple Wallet is temporarily unavailable.');

        return response()->json(['token' => $request->session()->token()], headers: self::NO_STORE);
    }

    public function issue(Request $request, Card $card, PrepareWalletCard $prepare, ApplePassBuilder $builder): Response
    {
        abort_unless($request->hasSession(), 401);
        abort_unless($this->enabled(), 404);

        try {
            $data = $prepare($card);
            $pass = $builder->build(
                $data,
                (string) config('wallet.apple.pass_type_identifier'),
                (string) config('wallet.apple.team_identifier'),
                (string) config('wallet.apple.organization_name'),
            );
        } catch (HttpException $exception) {
            throw $exception;
        } catch (RuntimeException|InvalidArgumentException|JsonException|SodiumException) {
            abort(503, 'Apple Wallet is temporarily unavailable.');
        }

        return response($pass, 200, self::NO_STORE + [
            'Content-Type' => 'application/vnd.apple.pkpass',
            'Content-Disposition' => 'attachment; filename="nought-one.pkpass"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function enabled(): bool
    {
        return config('wallet.apple.enabled') === true;
    }

    private function ready(): bool
    {
        return $this->tokens->isReady() && $this->signer->isReady();
    }
}
