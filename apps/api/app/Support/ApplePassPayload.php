<?php

namespace App\Support;

final class ApplePassPayload
{
    public function json(
        WalletCardData $card,
        string $passTypeIdentifier,
        string $teamIdentifier,
        string $organizationName,
    ): string {
        $secondaryFields = [];
        if (filled($card->jobTitle)) {
            $secondaryFields[] = ['key' => 'jobTitle', 'label' => 'Title', 'value' => $card->jobTitle];
        }
        if (filled($card->company)) {
            $secondaryFields[] = ['key' => 'company', 'label' => 'Company', 'value' => $card->company];
        }

        return json_encode([
            'formatVersion' => 1,
            'passTypeIdentifier' => $passTypeIdentifier,
            'teamIdentifier' => $teamIdentifier,
            'organizationName' => $organizationName,
            'serialNumber' => hash('sha256', $passTypeIdentifier."\0".$card->cardId),
            'description' => 'nought.one business card',
            'logoText' => 'nought.one',
            'backgroundColor' => 'rgb(23, 23, 23)',
            'foregroundColor' => 'rgb(255, 255, 255)',
            'labelColor' => 'rgb(204, 204, 204)',
            'generic' => [
                'primaryFields' => [['key' => 'name', 'value' => $card->displayName]],
                'secondaryFields' => $secondaryFields,
            ],
            'barcodes' => [[
                'format' => 'PKBarcodeFormatQR',
                'message' => $card->qrUrl,
                'messageEncoding' => 'iso-8859-1',
            ]],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
