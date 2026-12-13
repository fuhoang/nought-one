<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCardEventRequest;
use App\Models\Card;
use App\Models\User;
use App\Services\CardAvailability;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class PublicCardEventController extends Controller
{
    public function __invoke(StoreCardEventRequest $request, string $slug, CardAvailability $availability): Response
    {
        DB::transaction(function () use ($request, $slug, $availability): void {
            $identity = Card::query()->where('slug', $slug)->first(['id', 'user_id']);
            abort_if($identity === null, 404, 'Card unavailable.');

            // Share locks with other event writers, but serialize against owner and link mutations.
            $owner = User::query()->whereKey($identity->user_id)->sharedLock()->first(['id']);
            abort_if($owner === null, 404, 'Card unavailable.');
            $locked = $owner->cards()->whereKey($identity->id)->where('slug', $slug)->sharedLock()->first(['id']);
            abort_if($locked === null, 404, 'Card unavailable.');
            $card = $availability->findPublicCard($slug, CarbonImmutable::now('UTC'), $identity->id, $owner->id);
            abort_if($card === null, 404, 'Card unavailable.');
            $type = $request->validated('event_type');
            $linkId = $request->validated('link_id');
            $event = $card->events()->make(['event_type' => $type, 'source' => 'web']);
            if ($type === 'link_click') {
                $visibleLinks = $card->links()->where('is_visible', true);
                if ($linkId === null) {
                    abort_unless($visibleLinks->exists(), 422, 'No visible links are available.');
                } else {
                    $link = $visibleLinks->whereKey($linkId)->first();
                    abort_if($link === null, 422, 'Link unavailable.');
                    $url = parse_url($link->url);
                    abort_unless(isset($url['host'], $url['scheme'])
                        && in_array(strtolower($url['scheme']), ['http', 'https'], true)
                        && ! isset($url['user']) && ! isset($url['pass'])
                        && ! preg_match('/[\x00-\x20\x7f]/', $link->url), 422, 'Link unavailable.');
                    $event->card_link_id = $link->id;
                }
            }

            $event->save();
        });

        return response()->noContent()->header('Cache-Control', 'no-store');
    }
}
