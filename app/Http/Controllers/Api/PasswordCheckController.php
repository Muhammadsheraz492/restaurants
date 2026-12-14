<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Whether a password has turned up in a known data breach — the one part of
 * Password::defaults() the browser cannot check by itself. The password
 * fields ask this as the person types, so a "Strong" meter is never followed
 * by "this password has appeared in a data leak" on save.
 *
 * Uses the same Have I Been Pwned range lookup as the validation rule: only
 * the first five characters of the SHA-1 hash leave the server.
 */
class PasswordCheckController extends Controller
{
    public function __invoke(Request $request, UncompromisedVerifier $verifier): JsonResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string', 'max:255'],
        ]);

        // Mirrors AppServiceProvider: the breach check is off under tests.
        $breached = ! app()->environment('testing')
            && ! $verifier->verify(['value' => $data['password'], 'threshold' => 0]);

        return response()->json(['breached' => $breached]);
    }
}
