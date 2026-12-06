<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PublicCardResource;
use App\Services\CardAvailability;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

class PublicCardController extends Controller
{
    public function __invoke(string $slug, CardAvailability $availability): JsonResponse
    {
        $card = $availability->findPublicCard($slug, CarbonImmutable::now('UTC'));
        abort_if($card === null, 404, 'Card unavailable.');
        $card->load(['assets', 'links' => fn ($query) => $query->where('is_visible', true)]);

        return (new PublicCardResource($card))->response()->header('Cache-Control', 'private, no-store');
    }
}
