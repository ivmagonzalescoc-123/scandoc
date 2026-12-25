<?php

namespace App\Http\Controllers\Api;

use App\Enums\ActivityType;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Mail\PasswordResetCode;
use App\Models\PasswordReset;
use App\Models\User;
use App\Support\AccountMonitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

class PasswordResetController extends Controller
{
    private const CODES_PER_HOUR = 5;

    /** Each code allows a few guesses, so this also stops slow guessing. */
    private const CODES_PER_DAY = 10;

    public function __construct(private readonly AccountMonitor $monitor) {}

    /**
     * Emails a code to someone who forgot their password. The answer is the
     * same for an email without an account.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);
        $email = strtolower($data['email']);

        abort_if(blank(config('services.google.refresh_token')), 503, 'Codes can’t be sent right now. Contact the developer to get a new password.');

        // Counted in the database, because the cache is lost whenever the server starts.
        $sent = fn ($since): int => PasswordReset::where('email', $email)->where('created_at', '>', $since)->count();
        abort_if($sent(now()->subHour()) >= self::CODES_PER_HOUR, 429, 'Too many codes were sent to this email. Try again in an hour.');
        abort_if($sent(now()->subDay()) >= self::CODES_PER_DAY, 429, 'Too many codes were sent to this email. Try again tomorrow.');

        (new PasswordReset)->pruneAll();
        $user = User::where('email', $email)->first();
        [$reset, $token, $code] = PasswordReset::createWithCode(['email' => $email]);

        if ($user !== null) {
            try {
                Mail::mailer('gmail')->to($email)->send(new PasswordResetCode($user->first_name ?? $user->name, $code));
            } catch (Throwable $error) {
                report($error);
                $reset->delete();
                abort(503, 'The email with your code could not be sent. Please try again later.');
            }
        }

        return response()->json(['reset' => $token, 'email' => $email], 202);
    }

    /**
     * Sets the new password if the code from the email is right, logs out
     * every device and logs this one in.
     */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reset' => ['required', 'string', 'max:64'],
            'code' => ['required', 'string', 'max:10'],
            'password' => ['required', 'string', Password::defaults()],
            'device_name' => ['required', 'string', 'max:255'],
            'terms_version' => ['nullable', 'string', 'max:20'],
        ]);
        $reset = PasswordReset::findByCode($data['reset'], $data['code']);
        $user = User::where('email', $reset->email)->first() ?? throw PasswordReset::codeExpired();

        if ($user->disabled_at !== null) {
            throw ValidationException::withMessages(['code' => ['This account has been disabled.']]);
        }

        if ($user->isStaff() && mb_strlen($data['password']) < 12) {
            throw ValidationException::withMessages(['password' => ['Staff passwords need at least 12 characters.']]);
        }

        DB::transaction(function () use ($reset, $user, $data): void {
            // Only one request can remove it, so a code works once.
            if (PasswordReset::whereKey($reset->id)->delete() !== 1) {
                throw PasswordReset::codeExpired();
            }
            PasswordReset::where('email', $reset->email)->delete();

            // The screen says that logging in means agreeing to the terms.
            if (($data['terms_version'] ?? null) === config('membership.terms_version') && ! $user->hasAcceptedTerms()) {
                $user->acceptTerms($data['terms_version']);
            }

            // The code also shows that the email is theirs.
            $user->forceFill([
                'password' => $data['password'],
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->save();
            $user->tokens()->delete();
        });

        $this->monitor->record(ActivityType::PasswordChanged, $request, $user);
        $this->monitor->record(ActivityType::Login, $request, $user);
        $this->monitor->checkIn($request, $user);

        return response()->json([
            'token' => $user->createToken($data['device_name'])->plainTextToken,
            'user' => new UserResource($user),
        ]);
    }
}
