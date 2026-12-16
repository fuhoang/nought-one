<?php

namespace App\Http\Requests;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\InputBag;

final class RawStripeWebhookRequest extends Request
{
    /**
     * Laravel eagerly decodes JSON at capture time. The exact webhook route
     * instead keeps it opaque through capture and global input middleware.
     */
    public function json($key = null, $default = null): mixed
    {
        if ($this->getRealMethod() === 'POST' && $this->is('api/v1/billing/stripe/webhook')) {
            return $key === null ? new InputBag : $default;
        }

        return parent::json($key, $default);
    }
}
