<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\PublicCardResource;
use App\Models\Card;
use App\Services\WalletQrToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use SodiumException;

final class WalletQrController
{
    public function __invoke(Request $request, WalletQrToken $tokens, ?string $slug = null): JsonResponse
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

        $query = Card::query()->whereKey($identity['cardId'])->where('slug', $identity['slug'])->where('is_published', true);
        if ($slug !== null) {
            $query->with(['assets', 'links' => fn ($links) => $links->where('is_visible', true)]);
        }

        $card = $query->first();
        if ($card === null) {
            return response()->json(['message' => 'Card unavailable.'], 404, $headers);
        }

        if ($slug === null) {
            return response()->json(['slug' => $card->slug], 200, $headers);
        }

        return (new PublicCardResource($card))->response()->withHeaders($headers);
    }
}
