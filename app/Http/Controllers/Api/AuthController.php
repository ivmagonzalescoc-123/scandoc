<?php

namespace App\Http\Controllers\Api;

use App\Enums\ActivityType;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\AccountMonitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private readonly AccountMonitor $monitor) {}

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:255'],
            'terms_version' => ['nullable', 'string', 'max:20'],
        ]);

        $user = User::where('email', strtolower($data['email']))->first();

        // Checking a password takes time. Without an account it is checked against
        // a made-up one, so the time doesn't tell which emails have an account.
        $hash = $user->password ?? Cache::rememberForever('unknown-user-hash', fn () => Hash::make(Str::random(32)));
        $correct = Hash::check($data['password'], $hash);

        if (! $user || ! $correct) {
            $this->monitor->loginFailed($request, $user, strtolower($data['email']));

            throw ValidationException::withMessages([
                'email' => ['The email or password is incorrect.'],
            ]);
        }

        if ($user->disabled_at !== null) {
            throw ValidationException::withMessages([
                'email' => ['This account has been disabled.'],
            ]);
        }

        // The login screen says that logging in means agreeing to the terms.
        if (($data['terms_version'] ?? null) === config('membership.terms_version') && ! $user->hasAcceptedTerms()) {
            $user->acceptTerms($data['terms_version'])->save();
        }

        $this->monitor->record(ActivityType::Login, $request, $user);
        $this->monitor->checkIn($request, $user);

        return response()->json([
            'token' => $user->createToken($data['device_name'])->plainTextToken,
            'user' => new UserResource($user),
        ]);
    }

    public function logout(Request $request): Response
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }
}
