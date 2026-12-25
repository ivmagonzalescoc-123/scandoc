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
use Illuminate\Support\Str;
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
            'terms_accepted_at' => 'datetime',
            'last_seen_at' => 'datetime',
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
     * @return HasMany<Device, $this>
     */
    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    /**
     * @return HasMany<Activity, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    /** At least one letter, and besides letters only what names are written with, like O'Neil, Jr. */
    public const NAME = ['string', 'max:100', 'regex:/\p{L}/u', 'not_regex:/[^\p{L}\p{M} .\'’-]/u'];

    public const NAME_MESSAGES = [
        'first_name.regex' => 'Enter a first name.',
        'last_name.regex' => 'Enter a last name.',
        'first_name.not_regex' => 'Use letters only, without numbers or symbols.',
        'last_name.not_regex' => 'Use letters only, without numbers or symbols.',
    ];

    /**
     * Rules for changing a name: the first and last name, or a full name.
     *
     * @return array<string, list<string>>
     */
    public static function nameRules(): array
    {
        return [
            'first_name' => ['required_without:name', ...self::NAME],
            'last_name' => ['required_with:first_name', ...self::NAME],
            'name' => ['required_without:first_name', 'string', 'max:200'],
        ];
    }

    /**
     * Keeps the full name and its parts the same.
     *
     * @param  array{first_name?: string, last_name?: string, name?: string}  $data
     */
    public function fillName(array $data): static
    {
        $first = $data['first_name'] ?? (str_contains($data['name'], ' ') ? Str::beforeLast($data['name'], ' ') : $data['name']);
        $last = $data['last_name'] ?? (str_contains($data['name'] ?? '', ' ') ? Str::afterLast($data['name'], ' ') : null);

        return $this->forceFill([
            'first_name' => Str::limit(trim($first), 100, ''),
            'last_name' => $last === null ? null : Str::limit(trim($last), 100, ''),
            'name' => trim("$first $last"),
        ]);
    }

    public function acceptTerms(string $version): static
    {
        return $this->forceFill(['terms_version' => $version, 'terms_accepted_at' => now()]);
    }

    public function hasAcceptedTerms(): bool
    {
        return $this->terms_version === config('membership.terms_version');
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
     * The owner of ScanDoc: the admin with ADMIN_EMAIL, or the oldest admin if
     * nobody has it. No other admin can change this account.
     */
    public function isMainAdmin(): bool
    {
        if (! $this->isAdmin()) {
            return false;
        }

        $admins = fn () => self::where('role', UserRole::Admin);
        $email = strtolower(trim((string) config('membership.first_admin.email')));

        return $this->is($admins()->where('email', $email)->first() ?? $admins()->oldest('id')->first());
    }

    /**
     * Admins manage every other account except the main admin's; moderators
     * manage regular users only.
     */
    public function canManage(User $user): bool
    {
        if ($this->is($user) || $user->isMainAdmin()) {
            return false;
        }

        return $this->isAdmin() || ($this->role === UserRole::Moderator && ! $user->isStaff());
    }

    /**
     * Whether this staff member may see the phone number, devices and activity
     * of an account.
     */
    public function canMonitor(User $user): bool
    {
        return $this->isAdmin() || $this->is($user) || $this->canManage($user);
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
