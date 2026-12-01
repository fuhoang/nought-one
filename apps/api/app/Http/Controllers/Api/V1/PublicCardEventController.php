<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCardEventRequest;
use App\Models\Card;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class PublicCardEventController extends Controller
{
    public function __invoke(StoreCardEventRequest $request, string $slug): Response
    {
        DB::transaction(function () use ($request, $slug): void {
            // Serialize publication changes/deletion against the event insert.
            $card = Card::query()->where('slug', $slug)->lockForUpdate()->firstOrFail();
            abort_unless($card->is_published, 404);
            $type = $request->validated('event_type');
            if ($type === 'link_click') {
                abort_unless($card->links()->where('is_visible', true)->exists(), 422, 'No visible links are available.');
            }

            $card->events()->create(['event_type' => $type, 'source' => 'web']);
        });

        return response()->noContent()->header('Cache-Control', 'no-store');
    }
}
