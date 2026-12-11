<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // One password policy everywhere (issue #5): register, change,
        // reset and admin create/edit all use Password::defaults().
        // uncompromised() is intentionally omitted: it calls an external
        // API on every validation.
        Password::defaults(fn () => Password::min(8)->letters()->numbers());

        // Login: 5 attempts/minute per email+IP pair (credential stuffing
        // against one account) and 20/minute per IP overall (spraying
        // across accounts). Successful logins count too, which is fine at
        // these limits and keeps the limiter simple.
        RateLimiter::for('login', function (Request $request) {
            $email = Str::lower((string) $request->input('email'));

            return [
                Limit::perMinute(5)->by('login:' . $email . '|' . $request->ip()),
                Limit::perMinute(20)->by('login-ip:' . $request->ip()),
            ];
        });

        // Register / forgot-password / reset-password.
        RateLimiter::for('auth', function (Request $request) {
            $email = Str::lower((string) $request->input('email'));

            return [
                Limit::perMinute(5)->by('auth:' . $email . '|' . $request->ip()),
                Limit::perMinute(20)->by('auth-ip:' . $request->ip()),
            ];
        });
    }
}
