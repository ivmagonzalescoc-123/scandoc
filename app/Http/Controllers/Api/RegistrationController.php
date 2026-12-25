<?php

namespace App\Http\Controllers\Api;

use App\Enums\ActivityType;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Mail\VerificationCode;
use App\Models\PendingRegistration;
use App\Models\User;
use App\Support\AccountMonitor;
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

        $request->merge(['phone' => $this->internationalPhone($request->input('phone'))]);
        $data = $request->validate([
            'first_name' => ['required', ...User::NAME],
            'last_name' => ['required', ...User::NAME],
            // Philippine mobile numbers are 9 and nine more digits. The app checks the length for every country.
            'phone' => ['required', 'string', 'regex:/^\+(?:639\d{9}|(?!63)[1-9]\d{7,14})$/D'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::defaults()],
            'terms_version' => ['required', Rule::in([config('membership.terms_version')])],
            'device_name' => ['required', 'string', 'max:255'],
        ], [
            ...User::NAME_MESSAGES,
            'phone.regex' => 'Enter a mobile number like 0917 123 4567, or one that starts with + and the country code.',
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
        $user->fillName($data)->acceptTerms($data['terms_version'])->forceFill([
            'phone' => $data['phone'],
            'email_verified_at' => $emailVerified ? now() : null,
        ])->save();

        $this->monitor->record(ActivityType::Registered, $request, $user);
        $this->monitor->checkIn($request, $user);

        return response()->json([
            'token' => $user->createToken($deviceName)->plainTextToken,
            'user' => new UserResource($user),
        ], 201);
    }

    /**
     * Turns "0917 123 4567" into "+639171234567". Numbers from elsewhere need
     * their country code.
     */
    private function internationalPhone(mixed $phone): string
    {
        $digits = preg_replace('/[\s().-]+/', '', is_string($phone) ? $phone : '');

        return (string) preg_replace(['/^(?:0|63|0063)(9\d{9})$/', '/^00/'], ['+63$1', '+'], $digits);
    }
}
