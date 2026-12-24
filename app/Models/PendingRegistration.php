<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * Someone who signed up but did not enter the code from the email yet. Each
 * attempt has its own token, so a code only completes the sign-up it was sent
 * for: nobody can put their password on someone else's email.
 */
#[Fillable(['token', 'code', 'first_name', 'last_name', 'phone', 'email', 'password', 'terms_version', 'expires_at'])]
#[Hidden(['token', 'code', 'password'])]
class PendingRegistration extends Model
{
    use MassPrunable;

    public const MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'attempts' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::where('expires_at', '<', now());
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * With the app key, so the short codes can't be worked out from the database.
     */
    public static function hashCode(string $code, string $token): string
    {
        return hash_hmac('sha256', "$token|$code", (string) config('app.key'));
    }
}
