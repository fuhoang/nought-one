<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\PublicCardResource;
use App\Services\CardAvailability;
use App\Services\WalletQrToken;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use SodiumException;

final class WalletQrController
{
    public function __invoke(Request $request, WalletQrToken $tokens, CardAvailability $availability, ?string $slug = null): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            $identity = $tokens->decode($request->header('X-Wallet-QR', ''));
        } catch (RuntimeException|SodiumException) {
            return response()->json(['message' => 'Wallet QR is temporarily unavailable.'], 503, $headers);
        }

        if ($identity === null || ($slug !== null && $slug !== $identity['slug'])) {
            return response()->json(['message' => 'Card unavailable.'], 404, $headers);
        }

        $card = $availability->findPublicCard($identity['slug'], CarbonImmutable::now('UTC'), $identity['cardId']);
        if ($card === null) {
            return response()->json(['message' => 'Card unavailable.'], 404, $headers);
        }

        if ($slug === null) {
            return response()->json(['slug' => $card->slug], 200, $headers);
        }

        $card->load(['assets', 'links' => fn ($links) => $links->where('is_visible', true)]);

        return (new PublicCardResource($card))->response()->withHeaders($headers);
    }
}
