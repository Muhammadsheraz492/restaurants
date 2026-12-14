<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\SuperAdmin;
use App\Support\AccessCookie;
use App\Support\RememberMe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Platform super-admin authentication for /api/platform.
 */
class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $admin = SuperAdmin::where('email', $data['email'])->first();

        if (! $admin || ! Hash::check($data['password'], $admin->password)) {
            throw ValidationException::withMessages([
                'email' => ['These credentials do not match our records.'],
            ]);
        }

        if (! $admin->is_active) {
            throw ValidationException::withMessages([
                'email' => ['This account has been disabled.'],
            ]);
        }

        $token = $admin->createToken('platform')->plainTextToken;

        return response()->json([
            'token' => $token,
            'admin' => $this->payload($admin),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['admin' => $this->payload($request->user())]);
    }

    public function logout(Request $request, RememberMe $rememberMe): JsonResponse
    {
        $admin = $request->user();
        $admin?->currentAccessToken()?->delete();

        // Signing out also forgets the device: the remember token on the
        // account is blanked and the cookie expired.
        return response()
            ->json(['message' => 'Logged out.'])
            ->withCookie($rememberMe->forget($admin, $request))
            ->withCookie(app(AccessCookie::class)->forget(AccessCookie::SUPER_ADMIN, $request));
    }

    protected function payload(SuperAdmin $admin): array
    {
        return [
            'id' => $admin->id,
            'name' => $admin->name,
            'email' => $admin->email,
        ];
    }
}
