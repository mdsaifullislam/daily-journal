<?php

namespace App\Http\Controllers;

use App\Http\Requests\ChangePasswordRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * Handle user registration.
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $allowRegistration = filter_var(\App\Models\SystemSetting::get('allow_registration', true), FILTER_VALIDATE_BOOLEAN);
        if (! $allowRegistration) {
            return response()->json([
                'success' => false,
                'message' => 'New user registrations are currently closed by the system administrator.',
            ], 403);
        }

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            // role/is_admin are not mass assignable; DB defaults
            // (role=user, is_admin=false) apply to self-registration.
            'settings' => [
                'theme' => 'light',
                'auto_save' => true,
                'font_family' => 'sans',
            ],
        ]);

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'success' => true,
            'message' => 'Registration successful',
            'data' => [
                'user' => new UserResource($user),
                'token' => $token,
            ],
        ], 201);
    }

    /**
     * Handle user login.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        // Verify + mint the token under the user-row lock, the same lock
        // password change/reset/admin revocation take. Without it, a
        // login verifying against the old password could create its
        // token just after the revocation delete and survive it. With
        // the lock, either the token exists before revocation (and is
        // deleted) or the password check runs against the new hash.
        [$user, $token] = DB::transaction(function () use ($request) {
            $user = User::where('email', $request->email)->lockForUpdate()->first();

            if (! $user || ! Hash::check($request->password, $user->password)) {
                throw ValidationException::withMessages([
                    'email' => ['The provided credentials do not match our records.'],
                ]);
            }

            // Tokens expire (config/sanctum.php, 7 days by default) and
            // are revoked on password change/reset; other devices stay
            // signed in until then or until POST /logout-all.
            return [$user, $user->createToken('auth_token')->plainTextToken];
        });

        return response()->json([
            'success' => true,
            'message' => 'Login successful',
            'data' => [
                'user' => new UserResource($user),
                'token' => $token,
            ],
        ]);
    }

    /**
     * Handle user logout.
     */
    public function logout(Request $request): JsonResponse
    {
        // Stateful (cookie) Sanctum requests carry a TransientToken,
        // which has no delete() — guard like changePassword() does, and
        // end the web session too.
        $currentToken = $request->user()->currentAccessToken();
        if ($currentToken instanceof \Laravel\Sanctum\PersonalAccessToken) {
            $currentToken->delete();
        }
        $this->invalidateSession($request);

        return response()->json([
            'success' => true,
            'message' => 'Logged out successfully',
            'data' => null,
        ]);
    }

    /**
     * Revoke every token for the user (all devices).
     */
    public function logoutAll(Request $request): JsonResponse
    {
        $request->user()->tokens()->delete();
        // Token deletion alone leaves a cookie-authenticated user
        // logged in; invalidate the web session as well.
        $this->invalidateSession($request);

        return response()->json([
            'success' => true,
            'message' => 'Logged out from all devices successfully',
            'data' => null,
        ]);
    }

    private function invalidateSession(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }

    /**
     * Get authenticated user profile.
     */
    public function user(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'User profile retrieved',
            'data' => new UserResource($request->user()),
        ]);
    }

    /**
     * Update user profile.
     */
    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $data = $request->validated();

        $user = DB::transaction(function () use ($request, $data) {
            $user = User::where('id', $request->user()->id)->lockForUpdate()->firstOrFail();
            $emailChanged = isset($data['email']) && $data['email'] !== $user->email;

            if (isset($data['settings']) && is_array($data['settings'])) {
                $data['settings'] = array_merge($user->settings ?? [], $data['settings']);
            }
            $user->update($data);

            // Self-service email change revokes other sessions, matching
            // the admin path (email is the login identifier). The
            // current token is kept so the user is not logged out of
            // the session that just made the change.
            if ($emailChanged) {
                $currentToken = $request->user()->currentAccessToken();
                $currentTokenId = $currentToken instanceof \Laravel\Sanctum\PersonalAccessToken
                    ? $currentToken->id : null;
                $user->tokens()
                    ->when($currentTokenId, fn ($q) => $q->where('id', '!=', $currentTokenId))
                    ->delete();
            }

            return $user;
        });

        return response()->json([
            'success' => true,
            'message' => 'Profile updated successfully',
            'data' => new UserResource($user->fresh()),
        ]);
    }

    /**
     * Change user password.
     */
    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        // Credential change + token revocation in one transaction under
        // the user-row lock login() also takes (see login()).
        DB::transaction(function () use ($request) {
            $user = User::where('id', $request->user()->id)->lockForUpdate()->firstOrFail();
            $user->update([
                'password' => Hash::make($request->new_password),
            ]);

            // A password change must kick out other sessions: revoke
            // every token except the one making this request.
            $currentToken = $request->user()->currentAccessToken();
            $currentTokenId = $currentToken instanceof \Laravel\Sanctum\PersonalAccessToken ? $currentToken->id : null;
            $user->tokens()
                ->when($currentTokenId, fn ($q) => $q->where('id', '!=', $currentTokenId))
                ->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Password updated successfully',
            'data' => null,
        ]);
    }

    /**
     * Forgot password link request (mock/clean implementation).
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => 'required|email|exists:users,email']);

        // In development/demo, generate a password reset token
        $token = Str::random(60);

        \DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $request->email],
            ['token' => Hash::make($token), 'created_at' => now()]
        );

        return response()->json([
            'success' => true,
            'message' => 'Password reset token generated. In a production app this is sent by email.',
            'data' => [
                'demo_reset_token' => $token,
                'email' => $request->email,
            ],
        ]);
    }

    /**
     * Reset password with token.
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate([
            'token' => 'required|string',
            'email' => 'required|email|exists:users,email',
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        $record = \DB::table('password_reset_tokens')->where('email', $request->email)->first();

        if (! $record || ! Hash::check($request->token, $record->token)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired password reset token.',
                'data' => null,
            ], 422);
        }

        DB::transaction(function () use ($request) {
            $user = User::where('email', $request->email)->lockForUpdate()->firstOrFail();
            $user->password = Hash::make($request->password);
            $user->save();

            // Whoever held the old password (or a stolen token) is
            // logged out — atomically with the credential change.
            $user->tokens()->delete();

            DB::table('password_reset_tokens')->where('email', $request->email)->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Password has been reset successfully. You can now login.',
            'data' => null,
        ]);
    }
}

