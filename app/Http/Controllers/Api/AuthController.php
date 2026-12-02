<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    /** Minutes the old token keeps working after a refresh, so a lost response or retried request is not fatal. */
    private const REFRESH_GRACE_MINUTES = 5;

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:255'],
        ]);

        $user = User::where('email', $credentials['email'])->first();

        // Bad credentials are a 422 on `email` (the Laravel convention), not a 401.
        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => [trans('auth.failed')],
            ]);
        }

        return $this->tokenResponse($user, $user->createToken($credentials['device_name']));

    }// end login()

    public function refresh(Request $request): JsonResponse
    {
        $user = $request->user();
        $current = $user->currentAccessToken();

        // A session request carries a TransientToken and Sanctum::actingAs() an unsaved mock token:
        // neither is a stored token, so there is nothing to refresh.
        if (! $current instanceof PersonalAccessToken || ! $current->exists) {
            return response()->json(['message' => 'Only a personal access token can be refreshed.'], 400);
        }

        $newToken = DB::transaction(function () use ($user, $current) {
            $newToken = $user->createToken($current->name, $current->abilities);

            $graceEnds = now()->addMinutes(self::REFRESH_GRACE_MINUTES);
            $current->forceFill([
                'expires_at' => $current->expires_at && $current->expires_at->lt($graceEnds)
                    ? $current->expires_at
                    : $graceEnds,
            ])->save();

            return $newToken;
        });

        return $this->tokenResponse($user, $newToken);

    }// end refresh()

    public function logout(Request $request): Response
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();

    }// end logout()

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->userPayload($request->user()));

    }// end me()

    private function tokenResponse(User $user, NewAccessToken $newToken): JsonResponse
    {
        $expiration = config('sanctum.expiration');

        return response()->json([
            'token' => $newToken->plainTextToken,
            'expires_at' => $expiration
                ? $newToken->accessToken->created_at->copy()->addMinutes((int) $expiration)->utc()->toJSON()
                : null,
            'user' => $this->userPayload($user),
        ]);

    }// end tokenResponse()

    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
        ];

    }// end userPayload()

}// end class
