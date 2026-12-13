<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCardRequest;
use App\Http\Requests\UpdateCardRequest;
use App\Http\Resources\CardResource;
use App\Models\AccountEntitlement;
use App\Models\Card;
use App\Models\User;
use App\Services\CardAssetService;
use App\Services\CardAvailability;
use App\Services\CardCapacity;
use App\Services\Entitlements;
use App\Support\CardAppearance;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class CardController extends Controller
{
    public function index(Request $request, CardAvailability $availability): JsonResponse
    {
        Gate::authorize('viewAny', Card::class);

        // Validate the wire values; input trimming must not turn an invalid filter into a valid one.
        parse_str((string) $request->server('QUERY_STRING', ''), $query);
        $input = Validator::make($request->only('page') + array_intersect_key($query, ['archive_state' => true]), [
            'page' => ['sometimes', 'integer', 'min:1'],
            'archive_state' => ['sometimes', 'bail', 'required', 'string', 'in:all,active,archived'],
        ])->validate();

        $cards = $availability->ownerCardPage(
            $request->user(),
            $input['archive_state'] ?? 'all',
            (int) ($input['page'] ?? 1),
            CarbonImmutable::now('UTC'),
        );
        if (isset($input['archive_state'])) {
            $cards->appends('archive_state', $input['archive_state']);
        }

        return CardResource::collection($cards)->response()->header('Cache-Control', 'private, no-store');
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

    public function update(UpdateCardRequest $request, Card $card, CardAvailability $availability, Entitlements $entitlements): CardResource
    {
        $card = $this->persistCard(fn (): Card => $availability->mutate($request->user(), function (User $owner, ?AccountEntitlement $coverage, CarbonImmutable $at) use ($card, $request, $entitlements): Card {
            $current = $owner->cards()->findOrFail($card->getKey());
            $premium = $entitlements->hasEnforcedProAccess($coverage, $at);
            $current->fill(CardAppearance::forWrite($request->validated(), $premium, $current))->save();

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
