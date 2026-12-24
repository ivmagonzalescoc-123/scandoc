<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\PlanPeriod;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'role' => 'user',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'plan_expires_at' => 'datetime',
            'role' => UserRole::class,
            'disabled_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<SubscriptionEvent, $this>
     */
    public function subscriptionEvents(): HasMany
    {
        return $this->hasMany(SubscriptionEvent::class);
    }

    /**
     * @return HasOne<UserAvatar, $this>
     */
    public function avatar(): HasOne
    {
        return $this->hasOne(UserAvatar::class);
    }

    /**
     * Permanent Premium has no end date; otherwise it lasts until the period ends.
     */
    public function isPremium(): bool
    {
        return $this->isPermanentlyPremium()
            || ($this->plan_expires_at !== null && $this->plan_expires_at->isFuture());
    }

    public function isPermanentlyPremium(): bool
    {
        return $this->plan_period === PlanPeriod::Permanent->value;
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    public function isStaff(): bool
    {
        return $this->isAdmin() || $this->role === UserRole::Moderator;
    }

    /**
     * Admins manage every other account; moderators manage regular users only.
     */
    public function canManage(User $user): bool
    {
        if ($this->is($user)) {
            return false;
        }

        return $this->isAdmin() || ($this->role === UserRole::Moderator && ! $user->isStaff());
    }

    /**
     * Starts Premium, or adds the period to the time that is left.
     */
    public function grantPremium(
        PlanPeriod $period,
        string $source,
        ?User $actor = null,
        ?Voucher $voucher = null,
        int $amountCents = 0,
    ): void {
        DB::transaction(function () use ($period, $source, $actor, $voucher, $amountCents): void {
            $this->setRawAttributes(self::query()->lockForUpdate()->findOrFail($this->id)->getAttributes(), true);

            $start = $this->isPremium() && $this->plan_expires_at !== null ? $this->plan_expires_at : now();

            $this->forceFill([
                'plan_period' => $period->value,
                'plan_expires_at' => $period->endsAfter($start),
            ])->save();

            $this->subscriptionEvents()->create([
                'actor_id' => $actor?->id,
                'voucher_id' => $voucher?->id,
                'action' => 'granted',
                'source' => $source,
                'period' => $period,
                'expires_at' => $this->plan_expires_at,
                'amount_cents' => $amountCents,
            ]);
        });
    }

    /**
     * Ends Premium immediately.
     */
    public function endPremium(string $source, ?User $actor = null): void
    {
        DB::transaction(function () use ($source, $actor): void {
            $wasPremium = $this->isPremium();

            $this->forceFill(['plan_period' => null, 'plan_expires_at' => null])->save();

            if ($wasPremium) {
                $this->subscriptionEvents()->create([
                    'actor_id' => $actor?->id,
                    'action' => 'ended',
                    'source' => $source,
                ]);
            }
        });
    }
}
