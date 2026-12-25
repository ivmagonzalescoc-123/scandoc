<?php

namespace App\Providers;

use App\Mail\GmailTransport;
use App\Models\User;
use App\Support\Visitor;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The mobile app reads resources as plain objects, without a "data" wrapper.
        JsonResource::withoutWrapping();

        // The production server also refuses passwords known from data leaks. The
        // check sends only the first 5 characters of the password's hash.
        Password::defaults(fn () => $this->app->isProduction()
            ? Password::min(8)->uncompromised()
            : Password::min(8));

        // A session ends when it was not used for this long, so a token from a
        // lost phone does not work forever. Staff can do more, so theirs is shorter.
        Sanctum::authenticateAccessTokensUsing(function (PersonalAccessToken $token, bool $isValid): bool {
            $user = $token->tokenable;

            return $isValid
                && $user instanceof User
                && ($token->last_used_at ?? $token->created_at)->isAfter(now()->subDays($user->isStaff() ? 14 : 180));
        });

        Mail::extend('gmail', fn (): GmailTransport => new GmailTransport(config('services.google')));

        $this->limitRequests();
    }

    private function limitRequests(): void
    {
        $ip = Visitor::ip(...);

        // The limits per email hold even if someone keeps changing address. The
        // hourly ones stop slow guessing.
        RateLimiter::for('login', function (Request $request) use ($ip): array {
            $email = is_string($request->input('email')) ? strtolower($request->input('email')) : '';

            return [
                Limit::perMinute(10)->by("email:$email"),
                Limit::perHour(100)->by("email-hour:$email"),
                Limit::perHour(30)->by("email-ip:$email|{$ip($request)}"),
                Limit::perMinute(30)->by("ip:{$ip($request)}"),
            ];
        });

        // Many phones can share one address on a mobile network.
        RateLimiter::for('register', fn (Request $request) => [
            Limit::perMinute(10)->by("register:{$ip($request)}"),
            Limit::perHour(40)->by("register-hour:{$ip($request)}"),
        ]);

        RateLimiter::for('forgot-password', fn (Request $request) => [
            Limit::perMinute(10)->by("forgot-password:{$ip($request)}"),
            Limit::perHour(40)->by("forgot-password-hour:{$ip($request)}"),
        ]);

        // Each sign-up and password reset also allows only a few tries for its code.
        RateLimiter::for('verify', fn (Request $request) => Limit::perMinute(20)->by("verify:{$ip($request)}"));

        RateLimiter::for('news', fn (Request $request) => Limit::perMinute(120)->by("news:{$ip($request)}"));

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->id ?: $ip($request)));
    }
}
