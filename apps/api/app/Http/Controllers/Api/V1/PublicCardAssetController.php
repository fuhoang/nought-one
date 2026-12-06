<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\CardAssetService;
use App\Services\CardAvailability;
use Carbon\CarbonImmutable;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PublicCardAssetController extends Controller
{
    public function __invoke(string $slug, string $asset, CardAssetService $assets, CardAvailability $availability): StreamedResponse
    {
        $card = $availability->findPublicCard($slug, CarbonImmutable::now('UTC'));
        $image = $card?->assets()->find($asset);
        abort_if($image === null, 404, 'Card unavailable.');

        return $assets->content($image);
    }
}
