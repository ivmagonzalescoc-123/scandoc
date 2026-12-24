<?php

namespace App\Models;

use App\Enums\ActivityType;
use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A sign-up, a login, or something unusual. The privacy policy promises that
 * these are deleted after 180 days.
 */
#[Fillable(['user_id', 'type', 'unusual', 'email', 'ip', 'device', 'device_name', 'app_version'])]
class Activity extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ActivityType::class,
            'unusual' => 'boolean',
        ];
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(180));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Moderators see what regular users do, not other staff.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, User $staff): void
    {
        if (! $staff->isAdmin()) {
            $query->whereDoesntHave('user', fn (Builder $user) => $user->where('role', '!=', UserRole::User));
        }
    }
}
