<?php

namespace App\Services;

use App\Models\Card;
use App\Support\WalletCardData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

final class PrepareWalletCard
{
    public function __construct(private readonly WalletQrToken $tokens, private readonly CardAvailability $availability) {}

    public function __invoke(Card $card): WalletCardData
    {
        Gate::authorize('view', $card);
        $card = $this->availability->findPublicCard($card->slug, CarbonImmutable::now('UTC'), $card->id, $card->user_id);
        abort_if($card === null, 404, 'Card unavailable.');

        return new WalletCardData(
            cardId: $card->id,
            displayName: $card->display_name,
            jobTitle: $card->job_title,
            company: $card->company,
            qrUrl: $this->tokens->urlFor($card->id, $card->slug),
        );
    }
}
