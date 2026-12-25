<?php

namespace App\Http\Controllers\Api;

use App\Enums\ActivityType;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Mail\VerificationCode;
use App\Models\PendingRegistration;
use App\Models\User;
use App\Support\AccountMonitor;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

class RegistrationController extends Controller
{
    private const CODES_PER_HOUR = 5;

    public function __construct(private readonly AccountMonitor $monitor) {}

    /**
     * Emails a code and creates the account once it is entered. While no Gmail
     * account is connected, the account is created right away, and staff see
     * that its email was not checked.
     */
    public function store(Request $request): JsonResponse
    {
        abort_if($request->has('name') && ! $request->has('first_name'), 422, 'Update ScanDoc to create an account.');

        $request->merge(['phone' => Phone::international($request->input('phone'))]);
        $data = $request->validate([
            'first_name' => ['required', ...User::NAME],
            'last_name' => ['required', ...User::NAME],
            'phone' => Phone::rules(),
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::defaults()],
            'terms_version' => ['required', Rule::in([config('membership.terms_version')])],
            'device_name' => ['required', 'string', 'max:255'],
        ], [
            ...User::NAME_MESSAGES,
            ...Phone::MESSAGES,
            'terms_version.required' => 'Agree to the Terms and Privacy Policy to sign up.',
            'terms_version.in' => 'The Terms have changed. Update ScanDoc to sign up.',
        ]);

        if (blank(config('services.google.refresh_token'))) {
            return $this->createAccount($request, $data, $data['device_name'], emailVerified: false);
        }

        $limit = 'sign-up-codes:'.$data['email'];
        abort_if(RateLimiter::tooManyAttempts($limit, self::CODES_PER_HOUR), 429, 'Too many codes were sent to this email. Try again in an hour.');
        RateLimiter::hit($limit, 3600);

        PendingRegistration::where('expires_at', '<', now()->subDay())->delete();
        [$pending, $token, $code] = PendingRegistration::createWithCode($data);

        try {
            Mail::mailer('gmail')->to($data['email'])->send(new VerificationCode($data['first_name'], $code));
        } catch (Throwable $error) {
            report($error);
            $pending->delete();
            abort(503, 'The email with your code could not be sent. Please try again later.');
        }

        return response()->json(['sign_up' => $token, 'email' => $data['email']], 202);
    }

    /**
     * Creates the account if the code from the email is right.
     */
    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'sign_up' => ['required', 'string', 'max:64'],
            'code' => ['required', 'string', 'max:10'],
            'device_name' => ['required', 'string', 'max:255'],
        ]);
        $pending = PendingRegistration::findByCode($data['sign_up'], $data['code']);

        // Only one request can remove it, so a code makes one account.
        if (PendingRegistration::whereKey($pending->id)->delete() !== 1 || User::where('email', $pending->email)->exists()) {
            throw ValidationException::withMessages(['email' => ['This email already has an account. Log in instead.']]);
        }

        PendingRegistration::where('email', $pending->email)->delete();

        return $this->createAccount($request, [
            ...$pending->only(['first_name', 'last_name', 'phone', 'email', 'password', 'terms_version']),
        ], $data['device_name'], emailVerified: true);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createAccount(Request $request, array $data, string $deviceName, bool $emailVerified): JsonResponse
    {
        $user = new User(['email' => $data['email'], 'password' => $data['password']]);
        // Someone else can take the number while the code is on its way. The account is made without it then.
        $phone = $data['phone'] ?? null;
        $user->fillName($data)->acceptTerms($data['terms_version'])->forceFill([
            'phone' => $phone === null || User::where('phone', $phone)->exists() ? null : $phone,
            'email_verified_at' => $emailVerified ? now() : null,
        ])->save();

        $this->monitor->record(ActivityType::Registered, $request, $user);
        $this->monitor->checkIn($request, $user);

        return response()->json([
            'token' => $user->createToken($deviceName)->plainTextToken,
            'user' => new UserResource($user),
        ], 201);
    }
}
