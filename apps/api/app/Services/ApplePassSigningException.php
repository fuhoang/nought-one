<?php

namespace App\Services;

use RuntimeException;

final class ApplePassSigningException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Apple Wallet signing is unavailable.');
    }
}
