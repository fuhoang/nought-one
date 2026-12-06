<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCardRequest;
use App\Http\Requests\UpdateCardRequest;
use App\Http\Resources\CardResource;
use App\Models\Card;
use App\Models\User;
use App\Services\CardAssetService;
use App\Services\CardAvailability;
use App\Services\CardCapacity;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CardController extends Controller
{
    public function index(Request $request, CardAvailability $availability): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Card::class);

        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);

        $owner = $request->user();
        $cards = $owner->cards()->latest()->orderByDesc('id')->paginate(15);
        $availability->annotateOwnerCards($owner, $cards, CarbonImmutable::now('UTC'));

        return CardResource::collection($cards);
    }

    public function store(StoreCardRequest $request, CardCapacity $capacity, CardAvailability $availability): JsonResponse
    {
        $card = $this->persistCard(fn (): Card => $capacity->create($request->user(), $request->validated()));
        $availability->annotateOwnerCards($request->user(), [$card], CarbonImmutable::now('UTC'));

        return (new CardResource($card->load(['links', 'assets'])))->response()->setStatusCode(201);
    }

    public function show(Request $request, Card $card, CardAvailability $availability): CardResource
    {
        Gate::authorize('view', $card);
        $availability->annotateOwnerCards($request->user(), [$card], CarbonImmutable::now('UTC'));

        return new CardResource($card->load(['links', 'assets']));
    }

    public function update(UpdateCardRequest $request, Card $card, CardAvailability $availability): CardResource
    {
        $card = $this->persistCard(fn (): Card => $availability->mutate($request->user(), function (User $owner) use ($card, $request): Card {
            $current = $owner->cards()->findOrFail($card->getKey());
            $current->fill($request->validated())->save();

            return $current;
        }));
        $availability->annotateOwnerCards($request->user(), [$card], CarbonImmutable::now('UTC'));

        return new CardResource($card->load(['links', 'assets']));
    }

    public function destroy(Card $card, CardAssetService $assets): Response
    {
        Gate::authorize('delete', $card);

        $assets->deleteCard($card);

        return response()->noContent();
    }

    /** @param Closure(): Card $write */
    private function persistCard(Closure $write): Card
    {
        try {
            $card = $write();
        } catch (UniqueConstraintViolationException $exception) {
            if (! str_contains($exception->getMessage(), 'cards_slug_unique')) {
                throw $exception;
            }

            throw ValidationException::withMessages(['slug' => 'The slug has already been taken.']);
        }

        return $card->refresh();
    }
}
