<?php

namespace App\Support;

use App\Models\Card;
use Illuminate\Validation\ValidationException;

final class CardAppearance
{
    public const TEMPLATES = ['minimal', 'centered', 'compact'];

    public const PREMIUM_TEMPLATES = ['editorial', 'signature'];

    public const MODES = ['light', 'dark'];

    public const ACCENTS = ['neutral', 'slate', 'forest', 'navy'];

    public static function isCustomAccent(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A#[0-9a-fA-F]{6}\z/', $value) === 1;
    }

    /** @return array{template_key: string, theme_settings: array{mode: string, accent: string}} */
    public static function effective(Card $card): array
    {
        $premium = (bool) $card->can_use_premium_appearance;
        $templates = $premium ? [...self::TEMPLATES, ...self::PREMIUM_TEMPLATES] : self::TEMPLATES;
        $settings = $card->theme_settings;
        $accent = $settings['accent'] ?? null;
        $mode = $settings['mode'] ?? null;

        return [
            'template_key' => in_array($card->template_key, $templates, true) ? $card->template_key : 'minimal',
            'theme_settings' => [
                'mode' => in_array($mode, self::MODES, true) ? $mode : 'light',
                'accent' => match (true) {
                    in_array($accent, self::ACCENTS, true) => $accent,
                    $premium && self::isCustomAccent($accent) => strtoupper($accent),
                    default => 'neutral',
                },
            ],
        ];
    }

    /** @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    public static function forWrite(array $attributes, bool $premium, ?Card $current = null): array
    {
        $template = $attributes['template_key'] ?? null;
        $accent = $attributes['theme_settings']['accent'] ?? null;
        $errors = [];

        if (! $premium && in_array($template, self::PREMIUM_TEMPLATES, true) && $template !== $current?->template_key) {
            $errors['template_key'] = 'This Pro template is unavailable for your account.';
        }

        if (self::isCustomAccent($accent)) {
            $accent = strtoupper($accent);
            $savedAccent = $current?->theme_settings['accent'] ?? null;

            if (! $premium && (! self::isCustomAccent($savedAccent) || $accent !== strtoupper($savedAccent))) {
                $errors['theme_settings.accent'] = 'Custom accent colours are unavailable for your account.';
            }

            $attributes['theme_settings']['accent'] = $accent;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return CardQr::forWrite($attributes, $premium, $current);
    }
}
