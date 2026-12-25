<?php

namespace App\Models;

use App\Models\Concerns\ConfirmedByCode;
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
    use ConfirmedByCode, MassPrunable;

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
}
