<?php

namespace App\Services;

use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class WalletQrToken
{
    private const VERSION = "\x01";

    public function urlFor(string $cardId, string $slug): string
    {
        return $this->frontendOrigin().'/w/'.$this->encode($cardId, $slug);
    }

    public function isReady(): bool
    {
        if (! function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')) {
            return false;
        }

        try {
            $this->frontendOrigin();
            $this->activeKey();

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    public function encode(string $cardId, string $slug): string
    {
        if (! Str::isUuid($cardId) || ! self::validSlug($slug)) {
            throw new InvalidArgumentException('Invalid Wallet QR card identity.');
        }

        [$id, $key] = $this->activeKey();
        $header = self::VERSION.chr($id);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $plaintext = hex2bin(str_replace('-', '', $cardId)).$slug;
        $encrypted = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $this->aad($header), $nonce, $key);

        return $this->base64Url($header.$nonce.$encrypted);
    }

    /** @return array{int, string} */
    private function activeKey(): array
    {
        if (! function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')) {
            throw new RuntimeException('Wallet QR encryption is unavailable.');
        }

        $active = getenv('WALLET_QR_ACTIVE_KEY_ID');
        $keys = $this->keys();
        if ($active === false || ! isset($keys[$active])) {
            throw new RuntimeException('Wallet QR is not configured for issuance.');
        }

        return [(int) $active, $keys[$active]];
    }

    /** @return array{cardId: string, slug: string}|null */
    public function decode(string $token): ?array
    {
        if (strlen($token) < 79 || strlen($token) > 211 || ! preg_match('/\A[A-Za-z0-9_-]+\z/', $token)) {
            return null;
        }

        $bytes = base64_decode(strtr($token, '-_', '+/'), true);
        if ($bytes === false || $this->base64Url($bytes) !== $token || $bytes[0] !== self::VERSION) {
            return null;
        }

        $key = $this->keys()[ord($bytes[1])] ?? null;
        if ($key === null) {
            return null;
        }

        $header = substr($bytes, 0, 2);
        $nonce = substr($bytes, 2, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $encrypted = substr($bytes, 2 + strlen($nonce));
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($encrypted, $this->aad($header), $nonce, $key);
        if ($plaintext === false || ! self::validSlug(substr($plaintext, 16))) {
            return null;
        }

        $hex = bin2hex(substr($plaintext, 0, 16));
        $cardId = substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);

        return ['cardId' => $cardId, 'slug' => substr($plaintext, 16)];
    }

    /** @return array<int, string> */
    private function keys(): array
    {
        // Read secrets at runtime, not into the serialized Laravel config cache.
        $configured = getenv('WALLET_QR_KEYS');
        if ($configured === false || $configured === '') {
            return [];
        }

        $decoded = json_decode($configured);
        if (! is_object($decoded)) {
            throw new RuntimeException('Invalid Wallet QR key configuration.');
        }

        $keys = [];
        foreach (get_object_vars($decoded) as $id => $value) {
            $key = is_string($value) ? base64_decode($value, true) : false;
            if (! preg_match('/\A(?:0|[1-9][0-9]{0,2})\z/', (string) $id)
                || $id > 255 || $key === false || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
                throw new RuntimeException('Invalid Wallet QR key configuration.');
            }

            $keys[$id] = $key;
        }

        return $keys;
    }

    private function aad(string $header): string
    {
        return "nought.one/wallet-qr\0".$this->frontendOrigin()."\0".$header;
    }

    private function frontendOrigin(): string
    {
        $url = rtrim(config('app.frontend_url'), '/');
        $parts = parse_url($url);
        $scheme = $parts['scheme'] ?? '';
        $host = $parts['host'] ?? '';
        if (! in_array($scheme, ['http', 'https'], true) || $host === ''
            || isset($parts['path']) || isset($parts['query']) || isset($parts['fragment'])
            || isset($parts['user']) || ($scheme !== 'https' && app()->environment('production'))) {
            throw new RuntimeException('Invalid Wallet QR frontend origin.');
        }

        $port = $parts['port'] ?? null;
        $origin = $scheme.'://'.strtolower($host);
        if ($port !== null && $port !== ($scheme === 'https' ? 443 : 80)) {
            $origin .= ':'.$port;
        }

        return $origin;
    }

    private function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function validSlug(string $slug): bool
    {
        return strlen($slug) <= 100 && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug) === 1;
    }
}
