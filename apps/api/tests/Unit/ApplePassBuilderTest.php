<?php

namespace Tests\Unit;

use App\Services\ApplePassBuilder;
use App\Services\ApplePassSigner;
use App\Support\ApplePassPayload;
use App\Support\WalletCardData;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

final class ApplePassBuilderTest extends TestCase
{
    public function test_archive_contains_branding_and_a_signed_manifest_of_exact_source_bytes(): void
    {
        $card = new WalletCardData('ebc317c3-c3af-4cba-9192-0df954e72803', 'Alex Morgan', 'Designer', 'Studio Morgan', 'https://staging.nought.one/w/test-token');
        $signedManifest = null;
        $signer = $this->createMock(ApplePassSigner::class);
        $signer->expects($this->once())->method('sign')->willReturnCallback(function (string $manifest) use (&$signedManifest): string {
            $signedManifest = $manifest;

            return "\x30\x00";
        });

        $archive = (new ApplePassBuilder(new ApplePassPayload, $signer))->build($card, 'pass.one.nought.staging', 'TESTTEAMID', 'Nought One');
        $path = tempnam(sys_get_temp_dir(), 'wallet-test-');
        try {
            file_put_contents($path, $archive);
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path, ZipArchive::RDONLY));
            try {
                $this->assertSame($signedManifest, $zip->getFromName('manifest.json'));
                $this->assertSame("\x30\x00", $zip->getFromName('signature'));
                $manifest = json_decode($signedManifest, true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame(9, $zip->numFiles);
                $artwork = [
                    'icon.png' => 29, 'icon@2x.png' => 58, 'icon@3x.png' => 87,
                    'logo.png' => 32, 'logo@2x.png' => 64, 'logo@3x.png' => 96,
                ];
                $this->assertSame(['pass.json', ...array_keys($artwork)], array_keys($manifest));
                foreach ($manifest as $name => $hash) {
                    $this->assertSame(sha1($zip->getFromName($name)), $hash);
                }
                foreach ($artwork as $name => $size) {
                    $image = getimagesizefromstring($zip->getFromName($name));
                    $this->assertSame([$size, $size, IMAGETYPE_PNG], array_slice($image, 0, 3));
                }

                $pass = json_decode($zip->getFromName('pass.json'), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame(1, $pass['formatVersion']);
                $this->assertSame('pass.one.nought.staging', $pass['passTypeIdentifier']);
                $this->assertSame('TESTTEAMID', $pass['teamIdentifier']);
                $this->assertSame('Nought One', $pass['organizationName']);
                $this->assertSame('nought.one', $pass['logoText']);
                $this->assertSame(['primaryFields' => [['key' => 'name', 'value' => 'Alex Morgan']], 'secondaryFields' => [
                    ['key' => 'jobTitle', 'label' => 'Title', 'value' => 'Designer'],
                    ['key' => 'company', 'label' => 'Company', 'value' => 'Studio Morgan'],
                ]], $pass['generic']);
                $this->assertSame([['format' => 'PKBarcodeFormatQR', 'message' => $card->qrUrl, 'messageEncoding' => 'iso-8859-1']], $pass['barcodes']);
                $this->assertArrayNotHasKey('webServiceURL', $pass);
            } finally {
                $zip->close();
            }
        } finally {
            unlink($path);
        }
    }

    public function test_serial_is_stable_across_snapshots_and_separate_by_card_and_pass_type(): void
    {
        $payload = new ApplePassPayload;
        $card = new WalletCardData('ebc317c3-c3af-4cba-9192-0df954e72803', 'Alex Morgan', null, ' ', 'https://nought.one/w/original');
        $updated = new WalletCardData($card->cardId, 'Alex Lee', null, null, 'https://nought.one/w/updated');
        $other = new WalletCardData('46bbb615-fa88-435e-9544-5d15a29932d7', 'Alex Morgan', null, null, $card->qrUrl);

        $original = json_decode($payload->json($card, 'pass.one.nought', 'TESTTEAMID', 'Nought One'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([], $original['generic']['secondaryFields']);
        $serial = fn (WalletCardData $data, string $type): string => json_decode($payload->json($data, $type, 'TESTTEAMID', 'Nought One'), true, flags: JSON_THROW_ON_ERROR)['serialNumber'];
        $this->assertSame($original['serialNumber'], $serial($updated, 'pass.one.nought'));
        $this->assertNotSame($original['serialNumber'], $serial($card, 'pass.one.nought.staging'));
        $this->assertNotSame($original['serialNumber'], $serial($other, 'pass.one.nought'));
    }

    public function test_builder_does_not_return_a_package_without_a_signature(): void
    {
        $signer = $this->createStub(ApplePassSigner::class);
        $signer->method('sign')->willReturn('');
        $card = new WalletCardData('ebc317c3-c3af-4cba-9192-0df954e72803', 'Alex Morgan', null, null, 'https://nought.one/w/test-token');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Apple Wallet pass signature is empty.');
        (new ApplePassBuilder(new ApplePassPayload, $signer))->build($card, 'pass.one.nought', 'TESTTEAMID', 'Nought One');
    }
}
