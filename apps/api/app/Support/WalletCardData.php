<?php

namespace App\Support;

final readonly class WalletCardData
{
    public function __construct(
        public string $cardId,
        public string $displayName,
        public ?string $jobTitle,
        public ?string $company,
        public string $qrUrl,
    ) {}
}
