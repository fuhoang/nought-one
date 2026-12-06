<?php

namespace Tests\Feature\Cards;

use App\Models\Card;
use App\Services\ApplePassBuilder;
use App\Services\ApplePassSigner;
use App\Services\ApplePassSigningException;
use App\Services\OpenSslApplePassSigner;
use App\Support\WalletCardData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

final class ApplePassSigningTest extends TestCase
{
    use RefreshDatabase;

    private const PASS_TYPE = 'pass.one.nought.testing';

    private const TEAM = 'TESTTEAM01';

    private string $directory;

    /** @var array<string, string|false> */
    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/wallet-test-'.bin2hex(random_bytes(10));
        mkdir($this->directory, 0700);
        foreach ([
            'WALLET_APPLE_CERTIFICATE_BASE64', 'WALLET_APPLE_INTERMEDIATE_BASE64',
            'WALLET_APPLE_PRIVATE_KEY_BASE64', 'WALLET_APPLE_PRIVATE_KEY_PASSWORD',
            'WALLET_QR_ACTIVE_KEY_ID', 'WALLET_QR_KEYS',
        ] as $name) {
            $this->originalEnvironment[$name] = getenv($name);
            putenv($name);
        }

        config([
            'wallet.apple.enabled' => true,
            'wallet.apple.pass_type_identifier' => self::PASS_TYPE,
            'wallet.apple.team_identifier' => self::TEAM,
            'wallet.apple.organization_name' => 'Nought One',
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnvironment as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }

        foreach (glob($this->directory.'/*') as $path) {
            unlink($path);
        }

        rmdir($this->directory);
        parent::tearDown();
    }

    public function test_native_builder_signs_exact_manifest_with_detached_der_and_embedded_chain(): void
    {
        $this->setCredentials();
        $signer = $this->app->make(ApplePassSigner::class);
        $this->assertInstanceOf(OpenSslApplePassSigner::class, $signer);
        $this->assertTrue($signer->isReady());
        $card = new WalletCardData('ebc317c3-c3af-4cba-9192-0df954e72803', 'Alex Morgan', null, null, 'https://nought.one/w/test-token');
        $archive = $this->app->make(ApplePassBuilder::class)->build($card, self::PASS_TYPE, self::TEAM, 'Nought One');
        file_put_contents($this->directory.'/pass.pkpass', $archive);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->directory.'/pass.pkpass', ZipArchive::RDONLY));
        try {
            $manifest = $zip->getFromName('manifest.json');
            $signature = $zip->getFromName('signature');
        } finally {
            $zip->close();
        }

        $manifestFile = $this->directory.'/manifest.json';
        $signatureFile = $this->directory.'/signature';
        file_put_contents($manifestFile, $manifest);
        file_put_contents($signatureFile, $signature);
        $verify = fn (int $flags): bool => openssl_cms_verify(
            $manifestFile, $flags, null, [$this->directory.'/root.pem'],
            null, null, null, $signatureFile, OPENSSL_ENCODING_DER,
        );
        $flags = OPENSSL_CMS_BINARY | OPENSSL_CMS_DETACHED;
        $this->assertTrue($verify($flags));
        $this->assertFalse($verify(OPENSSL_CMS_BINARY));
        file_put_contents($manifestFile, $manifest."\n");
        $this->assertFalse($verify($flags));
    }

    public function test_missing_malformed_or_mismatched_credentials_fail_closed(): void
    {
        $signer = $this->app->make(OpenSslApplePassSigner::class);
        $this->assertFalse($signer->isReady());

        $this->setCredentials();
        config(['wallet.apple.pass_type_identifier' => 'pass.one.nought.other']);
        $this->assertFalse($signer->isReady());
        config(['wallet.apple.pass_type_identifier' => self::PASS_TYPE, 'wallet.apple.team_identifier' => 'WRONGTEAM1']);
        $this->assertFalse($signer->isReady());
        config(['wallet.apple.team_identifier' => self::TEAM]);

        putenv('WALLET_APPLE_PRIVATE_KEY_PASSWORD=incorrect');
        $this->assertFalse($signer->isReady());
        putenv('WALLET_APPLE_PRIVATE_KEY_PASSWORD=ephemeral-test-password');

        $originalKey = getenv('WALLET_APPLE_PRIVATE_KEY_BASE64');
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $otherKey);
        putenv('WALLET_APPLE_PRIVATE_KEY_BASE64='.base64_encode($otherKey));
        $this->assertFalse($signer->isReady());
        putenv('WALLET_APPLE_PRIVATE_KEY_BASE64='.$originalKey);

        putenv('WALLET_APPLE_INTERMEDIATE_BASE64='.base64_encode(file_get_contents($this->directory.'/root.pem')));
        $this->assertFalse($signer->isReady());
        putenv('WALLET_APPLE_CERTIFICATE_BASE64=malformed');
        $this->expectException(ApplePassSigningException::class);
        $this->expectExceptionMessage('Apple Wallet signing is unavailable.');
        $signer->sign('{}');
    }

    public function test_expired_certificate_is_not_ready(): void
    {
        $this->setCredentials(0);

        $this->assertFalse($this->app->make(OpenSslApplePassSigner::class)->isReady());
    }

    public function test_owner_can_issue_signed_pass_with_the_native_form_and_valid_csrf_only(): void
    {
        $this->setCredentials();
        $card = Card::factory()->published()->create();
        $this->actingAs($card->user, 'web')->withSession(['_token' => 'isolated-wallet-csrf'])
            ->withHeader('Origin', 'http://localhost:3000');
        $this->getJson('/api/v1/wallet/providers')->assertOk()->assertExactJson(['apple' => false]);
        putenv('WALLET_QR_ACTIVE_KEY_ID=1');
        putenv('WALLET_QR_KEYS='.json_encode([1 => base64_encode(random_bytes(32))], JSON_THROW_ON_ERROR));
        $this->getJson('/api/v1/wallet/providers')->assertOk()->assertExactJson(['apple' => true]);

        $this->app['env'] = 'local';
        $url = '/api/v1/cards/'.$card->id.'/wallet/apple';
        $headers = ['Accept' => 'text/html', 'Sec-Fetch-Site' => 'same-site'];
        $this->getJson('/api/v1/wallet/apple/form-token')->assertOk()
            ->assertExactJson(['token' => 'isolated-wallet-csrf'])
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->post($url, [], $headers)->assertStatus(419)->assertSee('Sign in to nought.one');
        $this->post($url, ['_token' => 'wrong'], $headers)->assertStatus(419);
        $download = $this->post($url, ['_token' => 'isolated-wallet-csrf'], $headers)
            ->assertOk()->assertHeader('Content-Type', 'application/vnd.apple.pkpass')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Content-Disposition', 'attachment; filename="nought-one.pkpass"');
        $this->assertStringStartsWith("PK\x03\x04", $download->getContent());
    }

    public function test_signer_failure_returns_a_generic_non_cacheable_error_instead_of_a_pass(): void
    {
        $card = Card::factory()->published()->create();
        putenv('WALLET_QR_ACTIVE_KEY_ID=1');
        putenv('WALLET_QR_KEYS='.json_encode([1 => base64_encode(random_bytes(32))], JSON_THROW_ON_ERROR));
        config(['app.debug' => false]);
        $signer = $this->createMock(ApplePassSigner::class);
        $signer->expects($this->once())->method('sign')->willThrowException(new \RuntimeException('Test-only signer diagnostic.'));
        $this->app->instance(ApplePassSigner::class, $signer);

        $this->actingAs($card->user, 'web')->withHeader('Origin', 'http://localhost:3000')
            ->postJson('/api/v1/cards/'.$card->id.'/wallet/apple')->assertServiceUnavailable()
            ->assertExactJson(['message' => 'Apple Wallet is temporarily unavailable.'])
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeaderMissing('Content-Disposition');
    }

    private function setCredentials(int $leafDays = 1): void
    {
        $config = $this->directory.'/openssl.cnf';
        file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n");
        $options = ['config' => $config, 'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
        $caOptions = $options + ['x509_extensions' => 'ca'];

        $rootKey = openssl_pkey_new($options);
        $rootCsr = openssl_csr_new(['CN' => 'Temporary Wallet root'], $rootKey, $options);
        $root = openssl_csr_sign($rootCsr, null, $rootKey, 1, $caOptions, 1);
        openssl_x509_export_to_file($root, $this->directory.'/root.pem');

        $intermediateKey = openssl_pkey_new($options);
        $intermediateCsr = openssl_csr_new(['CN' => 'Temporary Wallet intermediate'], $intermediateKey, $options);
        $intermediate = openssl_csr_sign($intermediateCsr, $root, $rootKey, 1, $caOptions, 2);
        openssl_x509_export($intermediate, $chainPem);

        $leafKey = openssl_pkey_new($options);
        $leafCsr = openssl_csr_new(['CN' => 'Temporary Wallet leaf', 'UID' => self::PASS_TYPE, 'OU' => self::TEAM], $leafKey, $options);
        $leaf = openssl_csr_sign($leafCsr, $intermediate, $intermediateKey, $leafDays, $options, 3);
        openssl_x509_export($leaf, $leafPem);
        openssl_pkey_export($leafKey, $keyPem, 'ephemeral-test-password', $options);

        putenv('WALLET_APPLE_CERTIFICATE_BASE64='.base64_encode($leafPem));
        putenv('WALLET_APPLE_INTERMEDIATE_BASE64='.base64_encode($chainPem));
        putenv('WALLET_APPLE_PRIVATE_KEY_BASE64='.base64_encode($keyPem));
        putenv('WALLET_APPLE_PRIVATE_KEY_PASSWORD=ephemeral-test-password');
    }
}
