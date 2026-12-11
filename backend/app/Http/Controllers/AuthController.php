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
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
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
            'role' => 'user',
            'is_admin' => false,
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
        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials do not match our records.'],
            ]);
        }

        // Revoke previous tokens optionally or generate new one
        $token = $user->createToken('auth_token')->plainTextToken;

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
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'success' => true,
            'message' => 'Logged out successfully',
            'data' => null,
        ]);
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
        $user = $request->user();

        $data = $request->validated();
        if (isset($data['settings']) && is_array($data['settings'])) {
            $currentSettings = $user->settings ?? [];
            $data['settings'] = array_merge($currentSettings, $data['settings']);
        }

        $user->update($data);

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
        $user = $request->user();

        $user->update([
            'password' => Hash::make($request->new_password),
        ]);

        // Revoke every other session; the current one stays signed in.
        $currentTokenId = $request->user()->currentAccessToken()?->id;
        $user->tokens()
            ->when($currentTokenId, fn ($query) => $query->where('id', '!=', $currentTokenId))
            ->delete();

        return response()->json([
            'success' => true,
            'message' => 'Password updated successfully',
            'data' => null,
        ]);
    }

    /**
     * Request a password reset link.
     *
     * The token is only ever delivered by email (with the default `log`
     * mailer it lands in the Laravel log for local development). It is
     * never returned in the API response, and the response is identical
     * whether or not the email belongs to an account, so this endpoint
     * cannot be used to take over an account or enumerate users.
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => 'required|email']);

        $user = User::where('email', $request->email)->first();

        if ($user) {
            $token = Str::random(60);

            \DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $user->email],
                ['token' => Hash::make($token), 'created_at' => now()]
            );

            $frontendUrl = rtrim(env('FRONTEND_URL', config('app.url')), '/');
            $resetUrl = $frontendUrl.'/reset-password?'.http_build_query([
                'email' => $user->email,
                'token' => $token,
            ]);
            $expireMinutes = (int) config('auth.passwords.users.expire', 60);

            try {
                Mail::raw(
                    "You requested a password reset for your Daily Journal account.\n\n"
                    ."Reset your password here (link expires in {$expireMinutes} minutes):\n{$resetUrl}\n\n"
                    ."If you did not request this, you can ignore this email.",
                    fn ($message) => $message->to($user->email)->subject('Reset your Daily Journal password')
                );
            } catch (\Throwable $e) {
                // Never leak mailer failures (or the token) to the caller.
                Log::error('Password reset email failed to send.', ['exception' => $e->getMessage()]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'If an account exists for that email, a password reset link has been sent.',
            'data' => null,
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
            'password' => 'required|string|min:8|confirmed',
        ]);

        $record = \DB::table('password_reset_tokens')->where('email', $request->email)->first();

        $expireMinutes = (int) config('auth.passwords.users.expire', 60);
        $isExpired = ! $record
            || ! $record->created_at
            || now()->diffInMinutes($record->created_at, true) > $expireMinutes;

        if ($isExpired || ! Hash::check($request->token, $record->token)) {
            if ($record && $isExpired) {
                \DB::table('password_reset_tokens')->where('email', $request->email)->delete();
            }

            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired password reset token.',
                'data' => null,
            ], 422);
        }

        $user = User::where('email', $request->email)->first();
        $user->password = Hash::make($request->password);
        $user->save();

        \DB::table('password_reset_tokens')->where('email', $request->email)->delete();

        // A reset must kick out every existing session.
        $user->tokens()->delete();

        return response()->json([
            'success' => true,
            'message' => 'Password has been reset successfully. You can now login.',
            'data' => null,
        ]);
    }
}

