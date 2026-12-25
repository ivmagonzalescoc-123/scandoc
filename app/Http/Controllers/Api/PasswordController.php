<?php

namespace App\Http\Controllers\Api;

use App\Enums\ActivityType;
use App\Http\Controllers\Controller;
use App\Support\AccountMonitor;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class PasswordController extends Controller
{
    /**
     * Changes the password and logs out every other device.
     */
    public function update(Request $request, AccountMonitor $monitor): Response
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', Password::defaults(), $request->user()->isStaff() ? 'min:12' : 'min:8', 'different:current_password'],
        ], ['password.different' => 'Choose a password that is different from the current one.']);

        $user = $request->user();

        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['The current password is incorrect.'],
            ]);
        }

        DB::transaction(function () use ($user, $data): void {
            $user->update(['password' => $data['password']]);
            $user->tokens()->whereKeyNot($user->currentAccessToken()->getKey())->delete();
        });

        $monitor->record(ActivityType::PasswordChanged, $request, $user);

        return response()->noContent();
    }
}
