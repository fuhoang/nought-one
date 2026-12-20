<?php

namespace App\Services\Billing;

final class StripeCurrency
{
    public static function fromConfiguration(mixed $currency): ?string
    {
        if (! is_string($currency)) {
            return null;
        }

        $currency = strtolower($currency);

        return in_array($currency, ['gbp', 'eur', 'usd'], true) ? $currency : null;
    }
}
