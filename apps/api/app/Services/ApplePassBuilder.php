<?php

namespace App\Services;

use App\Support\ApplePassPayload;
use App\Support\WalletCardData;
use RuntimeException;
use ZipArchive;

final class ApplePassBuilder
{
    private const ARTWORK = ['icon.png', 'icon@2x.png', 'icon@3x.png', 'logo.png', 'logo@2x.png', 'logo@3x.png'];

    public function __construct(
        private readonly ApplePassPayload $payload,
        private readonly ApplePassSigner $signer,
    ) {}

    /** Return the contents of a .pkpass archive. */
    public function build(
        WalletCardData $card,
        string $passTypeIdentifier,
        string $teamIdentifier,
        string $organizationName,
    ): string {
        $files = ['pass.json' => $this->payload->json($card, $passTypeIdentifier, $teamIdentifier, $organizationName)];
        foreach (self::ARTWORK as $name) {
            $bytes = @file_get_contents(__DIR__.'/../../resources/wallet/apple/'.$name);
            if ($bytes === false || $bytes === '') {
                throw new RuntimeException('Apple Wallet artwork is unavailable.');
            }
            $files[$name] = $bytes;
        }

        $manifest = json_encode(array_map(sha1(...), $files), JSON_THROW_ON_ERROR);
        $signature = $this->signer->sign($manifest);
        if ($signature === '') {
            throw new RuntimeException('Apple Wallet pass signature is empty.');
        }

        return $this->archive($files + ['manifest.json' => $manifest, 'signature' => $signature]);
    }

    /** @param array<string, string> $files */
    private function archive(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'wallet-pass-');
        if ($path === false) {
            throw new RuntimeException('Could not allocate an Apple Wallet archive.');
        }

        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not open an Apple Wallet archive.');
            }

            try {
                foreach ($files as $name => $bytes) {
                    if (! $zip->addFromString($name, $bytes)) {
                        throw new RuntimeException('Could not add an Apple Wallet archive entry.');
                    }
                }
            } finally {
                $closed = $zip->close();
            }

            $bytes = $closed ? file_get_contents($path) : false;
            if ($bytes === false || $bytes === '') {
                throw new RuntimeException('Could not write an Apple Wallet archive.');
            }

            return $bytes;
        } finally {
            unlink($path);
        }
    }
}
