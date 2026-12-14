<?php

namespace App\Rules;

use App\Http\Controllers\Api\V1\Customers\CustomerController;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A phone number a person could actually dial: 7-15 digits once spaces,
 * dashes, dots and brackets are dropped, with an optional + country code.
 * The same rule customers and suppliers are held to.
 */
class RealPhone implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! preg_match(CustomerController::PHONE_PATTERN, preg_replace('/[\s\-().]/', '', (string) $value))) {
            $fail(CustomerController::PHONE_MESSAGE);
        }
    }
}
