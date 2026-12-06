<?php

namespace App\Services;

use App\Models\Card;
use App\Support\WalletCardData;
use Illuminate\Support\Facades\Gate;

final class PrepareWalletCard
{
    public function __construct(private readonly WalletQrToken $tokens) {}

    public function __invoke(Card $card): WalletCardData
    {
        Gate::authorize('view', $card);
        abort_unless($card->is_published, 404);

        return new WalletCardData(
            cardId: $card->id,
            displayName: $card->display_name,
            jobTitle: $card->job_title,
            company: $card->company,
            qrUrl: $this->tokens->urlFor($card->id, $card->slug),
        );
    }
}
