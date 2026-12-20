<?php

namespace Tests\Unit;

use App\Services\Billing\StripeCurrency;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class StripeCurrencyTest extends TestCase
{
    #[TestWith(['GBP', 'gbp'])]
    #[TestWith(['gbp', 'gbp'])]
    #[TestWith(['EuR', 'eur'])]
    #[TestWith(['USD', 'usd'])]
    #[TestWith(['JPY', null])]
    #[TestWith([' gbp', null])]
    #[TestWith(["gbp\n", null])]
    #[TestWith(['', null])]
    #[TestWith([null, null])]
    #[TestWith([123, null])]
    public function test_only_supported_currency_codes_normalize_to_stripe_format(mixed $configured, ?string $expected): void
    {
        $this->assertSame($expected, StripeCurrency::fromConfiguration($configured));
    }
}
