<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCardAssetRequest;
use App\Http\Resources\CardAssetResource;
use App\Models\Card;
use App\Models\CardAsset;
use App\Services\CardAssetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CardAssetController extends Controller
{
    public function index(Card $card): AnonymousResourceCollection
    {
        Gate::authorize('view', $card);

        return CardAssetResource::collection($card->assets()->orderBy('type')->get());
    }

    public function store(StoreCardAssetRequest $request, Card $card, CardAssetService $assets): JsonResponse
    {
        $file = $request->validated('file');
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            throw ValidationException::withMessages(['file' => 'The file must be a valid upload.']);
        }

        $asset = $assets->store($card, $request->validated('type'), $file);

        return (new CardAssetResource($asset))->response()->setStatusCode($asset->wasRecentlyCreated ? 201 : 200);
    }

    public function content(Card $card, CardAsset $asset, CardAssetService $assets): StreamedResponse
    {
        Gate::authorize('view', $card);

        return $assets->content($asset);
    }

    public function destroy(Card $card, CardAsset $asset, CardAssetService $assets): Response
    {
        Gate::authorize('update', $card);
        $assets->delete($card, $asset);

        return response()->noContent();
    }
}
