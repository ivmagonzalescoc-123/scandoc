<?php

namespace App\Models;

use App\Models\Concerns\ConfirmedByCode;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * Someone who forgot their password. Also made for an email without an
 * account, so that the answers don't tell which emails have one. Kept for a
 * day, to limit how many codes go to one email.
 */
#[Fillable(['token', 'code', 'email', 'expires_at'])]
#[Hidden(['token', 'code'])]
class PasswordReset extends Model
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
            'attempts' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDay());
    }
}
