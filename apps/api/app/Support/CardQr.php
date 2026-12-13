<?php

namespace App\Support;

use App\Models\Card;
use Illuminate\Validation\ValidationException;

final class CardQr
{
    public const DEFAULTS = ['foreground' => '#000000', 'background' => '#FFFFFF', 'include_logo' => false];

    public static function saved(Card $card): array
    {
        return self::normalize($card->theme_settings['qr'] ?? null) ?? self::DEFAULTS;
    }

    public static function effective(Card $card): array
    {
        return $card->can_use_premium_appearance ? self::saved($card) : self::DEFAULTS;
    }

    public static function forWrite(array $attributes, bool $premium, ?Card $current = null): array
    {
        $stored = $current?->theme_settings['qr'] ?? null;
        if (array_key_exists('qr_settings', $attributes)) {
            $settings = self::normalize($attributes['qr_settings']);
            if ($settings === null) {
                throw ValidationException::withMessages(['qr_settings' => 'Use a dark foreground and light background with at least 7:1 contrast.']);
            }

            if (! $premium && $settings !== self::DEFAULTS && $settings !== self::normalize($stored)) {
                throw ValidationException::withMessages(['qr_settings' => 'Custom QR branding is unavailable for your account.']);
            }

            $stored = $settings === self::DEFAULTS ? null : $settings;
            unset($attributes['qr_settings']);
            if (! array_key_exists('theme_settings', $attributes)) {
                $attributes['theme_settings'] = $current?->theme_settings;
                if (is_array($attributes['theme_settings'])) {
                    unset($attributes['theme_settings']['qr']);
                    $attributes['theme_settings'] = $attributes['theme_settings'] ?: null;
                }
            }
        }

        if ($stored !== null && array_key_exists('theme_settings', $attributes)) {
            $attributes['theme_settings']['qr'] = $stored;
        }

        return $attributes;
    }

    private static function normalize(mixed $settings): ?array
    {
        if (! is_array($settings)
            || ! CardAppearance::isCustomAccent($settings['foreground'] ?? null)
            || ! CardAppearance::isCustomAccent($settings['background'] ?? null)
            || ! is_bool($settings['include_logo'] ?? null)) {
            return null;
        }

        $foreground = self::luminance($settings['foreground']);
        $background = self::luminance($settings['background']);

        if (($background + 0.05) / ($foreground + 0.05) < 7) {
            return null;
        }

        return [
            'foreground' => strtoupper($settings['foreground']),
            'background' => strtoupper($settings['background']),
            'include_logo' => $settings['include_logo'],
        ];
    }

    private static function luminance(string $hex): float
    {
        $linearize = static function (string $channel): float {
            $srgb = hexdec($channel) / 255;

            return $srgb <= 0.04045 ? $srgb / 12.92 : (($srgb + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $linearize(substr($hex, 1, 2))
            + 0.7152 * $linearize(substr($hex, 3, 2))
            + 0.0722 * $linearize(substr($hex, 5, 2));
    }
}
