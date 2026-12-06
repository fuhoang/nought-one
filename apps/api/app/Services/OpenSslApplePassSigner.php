<?php

namespace App\Services;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;

final class OpenSslApplePassSigner implements ApplePassSigner
{
    public function isReady(): bool
    {
        try {
            $this->credentials();

            return true;
        } catch (ApplePassSigningException) {
            return false;
        }
    }

    public function sign(#[\SensitiveParameter] string $manifest): string
    {
        [$certificate, $privateKey, $intermediatePem] = $this->credentials();

        $paths = [];
        try {
            $input = $this->temporaryFile($paths);
            $output = $this->temporaryFile($paths);
            $chain = $this->temporaryFile($paths);

            if (@file_put_contents($input, $manifest) !== strlen($manifest)
                || @file_put_contents($chain, $intermediatePem) !== strlen($intermediatePem)
                || ! @openssl_cms_sign($input, $output, $certificate, $privateKey, null,
                    OPENSSL_CMS_BINARY | OPENSSL_CMS_DETACHED, OPENSSL_ENCODING_DER, $chain)) {
                throw new ApplePassSigningException;
            }

            $signature = @file_get_contents($output);
            if ($signature === false || $signature === '') {
                throw new ApplePassSigningException;
            }

            return $signature;
        } finally {
            foreach ($paths as $path) {
                @unlink($path);
            }
        }
    }

    /** @return array{OpenSSLCertificate, OpenSSLAsymmetricKey, string} */
    private function credentials(): array
    {
        $passType = config('wallet.apple.pass_type_identifier');
        $team = config('wallet.apple.team_identifier');
        $organization = config('wallet.apple.organization_name');
        if (! function_exists('openssl_cms_sign')
            || ! is_string($passType) || ! preg_match('/\Apass\.[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+\z/', $passType)
            || ! is_string($team) || ! preg_match('/\A[A-Z0-9]{10}\z/', $team)
            || ! is_string($organization) || trim($organization) === '') {
            throw new ApplePassSigningException;
        }

        $certificate = @openssl_x509_read($this->pem('WALLET_APPLE_CERTIFICATE_BASE64'));
        $intermediatePem = $this->pem('WALLET_APPLE_INTERMEDIATE_BASE64');
        $intermediate = @openssl_x509_read($intermediatePem);
        $privateKey = @openssl_pkey_get_private(
            $this->pem('WALLET_APPLE_PRIVATE_KEY_BASE64'),
            (string) getenv('WALLET_APPLE_PRIVATE_KEY_PASSWORD'),
        );
        if ($certificate === false || $intermediate === false || $privateKey === false) {
            throw new ApplePassSigningException;
        }

        $leaf = openssl_x509_parse($certificate, false);
        $issuer = openssl_x509_parse($intermediate, false);
        $issuerKey = openssl_pkey_get_public($intermediate);
        $now = time();
        if ($leaf === false || $issuer === false || $issuerKey === false
            || ($leaf['subject']['userId'] ?? $leaf['subject']['UID'] ?? null) !== $passType
            || ($leaf['subject']['organizationalUnitName'] ?? null) !== $team
            || $leaf['issuer'] !== $issuer['subject']
            || ! str_starts_with($issuer['extensions']['basicConstraints'] ?? '', 'CA:TRUE')
            || ! $this->validAt($leaf, $now) || ! $this->validAt($issuer, $now)
            || ! openssl_x509_check_private_key($certificate, $privateKey)
            || openssl_x509_verify($certificate, $issuerKey) !== 1) {
            throw new ApplePassSigningException;
        }

        return [$certificate, $privateKey, $intermediatePem];
    }

    /** @param array<string, mixed> $certificate */
    private function validAt(array $certificate, int $now): bool
    {
        return $certificate['validFrom_time_t'] <= $now && $now < $certificate['validTo_time_t'];
    }

    private function pem(string $variable): string
    {
        $encoded = getenv($variable);
        $pem = $encoded === false ? false : base64_decode($encoded, true);
        if ($pem === false || ! str_starts_with($pem, '-----BEGIN ')) {
            throw new ApplePassSigningException;
        }

        return $pem;
    }

    /** @param list<string> $paths */
    private function temporaryFile(array &$paths): string
    {
        $path = @tempnam(sys_get_temp_dir(), 'wallet-sign-');
        if ($path === false) {
            throw new ApplePassSigningException;
        }

        $paths[] = $path;

        return $path;
    }
}
