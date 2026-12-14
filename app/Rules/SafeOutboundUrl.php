<?php

namespace App\Rules;

use App\Support\OutboundUrl;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A URL the server may call: https, an allowlisted host, and not this server
 * or the private network (SEC-009, see OutboundUrl).
 */
class SafeOutboundUrl implements ValidationRule
{
    /** @param  list<string>  $allowedHosts */
    public function __construct(protected array $allowedHosts) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($problem = OutboundUrl::problem((string) $value, $this->allowedHosts)) {
            $fail($problem);
        }
    }
}
