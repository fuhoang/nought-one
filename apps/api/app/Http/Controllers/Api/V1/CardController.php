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
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Card::class);

        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);

        return CardResource::collection(
            $request->user()->cards()->latest()->orderByDesc('id')->paginate(15)
        );
    }

    public function store(StoreCardRequest $request, CardCapacity $capacity): JsonResponse
    {
        $card = $this->persistCard(fn (): Card => $capacity->create($request->user(), $request->validated()));

        return (new CardResource($card->load(['links', 'assets'])))->response()->setStatusCode(201);
    }

    public function show(Card $card): CardResource
    {
        Gate::authorize('view', $card);

        return new CardResource($card->load(['links', 'assets']));
    }

    public function update(UpdateCardRequest $request, Card $card, CardAvailability $availability): CardResource
    {
        $card = $this->persistCard(fn (): Card => $availability->mutate($request->user(), function (User $owner) use ($card, $request): Card {
            $current = $owner->cards()->findOrFail($card->getKey());
            $current->fill($request->validated())->save();

            return $current;
        }));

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
