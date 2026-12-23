<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

#[Signature('app:create-first-admin')]
#[Description('Create the first admin from ADMIN_EMAIL and ADMIN_PASSWORD, if there is no admin yet')]
class CreateFirstAdmin extends Command
{
    /**
     * Does nothing once an admin exists, so it is safe to run at every start.
     */
    public function handle(): int
    {
        if (User::where('role', UserRole::Admin)->exists()) {
            $this->info('An admin already exists.');

            return self::SUCCESS;
        }

        $credentials = [
            'email' => strtolower(trim((string) config('membership.first_admin.email'))),
            'password' => (string) config('membership.first_admin.password'),
        ];

        if ($credentials['email'] === '') {
            $this->warn('No admin yet. Set ADMIN_EMAIL and ADMIN_PASSWORD, then run this again.');

            return self::SUCCESS;
        }

        $validator = Validator::make($credentials, [
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:12'],
        ]);

        if ($validator->fails()) {
            $this->error('No admin was created: '.$validator->errors()->first());

            return self::FAILURE;
        }

        // Someone may already have signed up with this email, so their password and sessions are replaced.
        $user = User::firstOrNew(['email' => $credentials['email']], ['name' => 'Admin']);
        $user->forceFill([
            'password' => $credentials['password'],
            'role' => UserRole::Admin,
            'disabled_at' => null,
        ])->save();
        $user->tokens()->delete();

        $this->info('The first admin was created.');

        return self::SUCCESS;
    }
}
