<?php

namespace App\Services;

interface ApplePassSigner
{
    /** Return the binary DER-encoded detached CMS signature of the exact manifest bytes. */
    public function sign(string $manifest): string;
}
