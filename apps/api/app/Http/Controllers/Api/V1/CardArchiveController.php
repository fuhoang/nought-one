<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\CardResource;
use App\Models\Card;
use App\Services\CardAvailability;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class CardArchiveController
{
    public function store(Request $request, Card $card, CardAvailability $availability): JsonResponse
    {
        return $this->mutate($card, fn (): Card => $availability->archive($request->user(), $card->id));
    }

    public function destroy(Request $request, Card $card, CardAvailability $availability): JsonResponse
    {
        try {
            return $this->mutate($card, fn (): Card => $availability->restore($request->user(), $card->id));
        } catch (ConflictHttpException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => 'restore_capacity_exceeded',
            ], 409)->header('Cache-Control', 'private, no-store');
        }
    }

    public static function notFound(): JsonResponse
    {
        return response()->json(['message' => 'Not Found.'], 404)
            ->header('Cache-Control', 'private, no-store');
    }

    /** @param Closure(): Card $operation */
    private function mutate(Card $card, Closure $operation): JsonResponse
    {
        if (Gate::denies('update', $card)) {
            return self::notFound();
        }

        try {
            $updated = $operation();
        } catch (ModelNotFoundException) {
            return self::notFound();
        }

        return (new CardResource($updated))->response()->header('Cache-Control', 'private, no-store');
    }
}
