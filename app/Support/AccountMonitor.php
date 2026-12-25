<?php

namespace App\Support;

use App\Enums\ActivityType;
use App\Models\Activity;
use App\Models\Device;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Keeps the record of sign-ups and logins that staff see, and notices unusual
 * use. It only reports: staff decide what to block.
 */
class AccountMonitor
{
    /** Accounts on one phone before it counts as unusual. */
    private const MANY_ACCOUNTS = 3;

    /** Wrong passwords in an hour before it counts as guessing. */
    private const GUESSES_FOR_ACCOUNT = 10;

    private const GUESSES_FROM_ADDRESS = 20;

    /** Stops someone from filling the database with failed logins. */
    private const RECORDED_FROM_ADDRESS = 60;

    public function record(ActivityType $type, Request $request, ?User $user = null, ?string $email = null): void
    {
        $visitor = Visitor::from($request);

        Activity::create([
            'user_id' => $user?->id,
            'type' => $type,
            'unusual' => $type->isUnusual(),
            'email' => $user === null ? $email : null,
            'ip' => $visitor->ip,
            'device' => $visitor->device,
            'device_name' => $visitor->deviceName,
            'app_version' => $visitor->appVersion,
        ]);

        // Old entries go at every start of the server, and now and then here, in
        // case it runs for long.
        if (random_int(1, 200) === 1) {
            (new Activity)->pruneAll();
            (new Device)->pruneAll();
        }
    }

    /**
     * Records something unusual once a day for the same account, or for the
     * same address when there is no account.
     */
    public function alert(ActivityType $type, Request $request, ?User $user = null, ?string $email = null): void
    {
        $known = Activity::where('type', $type)
            ->where('created_at', '>', now()->subDay())
            ->when(
                $user,
                fn ($query) => $query->where('user_id', $user->id),
                fn ($query) => $query->where('ip', Visitor::ip($request)),
            )->exists();

        if (! $known) {
            $this->record($type, $request, $user, $email);
        }
    }

    public function loginFailed(Request $request, ?User $user, string $email): void
    {
        $recent = fn () => Activity::where('type', ActivityType::LoginFailed)->where('created_at', '>', now()->subHour());
        $fromAddress = $recent()->where('ip', Visitor::ip($request))->count();

        if ($fromAddress < self::RECORDED_FROM_ADDRESS) {
            $this->record(ActivityType::LoginFailed, $request, $user, $email);
        }

        $forAccount = $user === null ? 0 : $recent()->where('user_id', $user->id)->count();

        if ($forAccount >= self::GUESSES_FOR_ACCOUNT || $fromAddress + 1 >= self::GUESSES_FROM_ADDRESS) {
            $this->alert(ActivityType::PasswordGuessing, $request, $user, $email);
        }
    }

    /**
     * Notes when an account is used, and on which phone. Called when the app
     * logs in and whenever it checks the account.
     */
    public function checkIn(Request $request, User $user): void
    {
        if ($user->last_seen_at === null || $user->last_seen_at->isBefore(now()->subMinutes(5))) {
            $user->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        $visitor = Visitor::from($request);

        if ($visitor->device === null) {
            return;
        }

        $device = Device::firstOrNew(['user_id' => $user->id, 'identifier' => $visitor->device]);
        $lastSeen = $device->last_seen_at;

        // The app counts up; a lower number means it was installed again.
        $newUses = $visitor->premiumUses < $device->premium_uses
            ? $visitor->premiumUses
            : $visitor->premiumUses - $device->premium_uses;

        $device->fill([
            'name' => $visitor->deviceName,
            'app_version' => $visitor->appVersion,
            'ip' => $visitor->ip,
            'premium_uses' => $visitor->premiumUses,
        ]);

        // Checking in happens often; writing every time is not needed.
        if ($device->isDirty() || $lastSeen === null || $lastSeen->isBefore(now()->subMinutes(5))) {
            $device->fill(['last_seen_at' => now()])->save();
        }

        if ($user->isStaff()) {
            return;
        }

        if ($lastSeen === null && Device::where('identifier', $visitor->device)->count() >= self::MANY_ACCOUNTS) {
            $this->alert(ActivityType::ManyAccounts, $request, $user);
        }

        if (! in_array($visitor->appSignature, config('membership.app_signatures'), true)) {
            $this->alert(ActivityType::ModifiedApp, $request, $user);
        }

        if ($newUses > 0 && ! $this->hadPremiumSince($user, $lastSeen ?? now()->subMonth())) {
            $this->alert(ActivityType::PremiumWithoutAccess, $request, $user);
        }
    }

    /**
     * An honest phone can report use from before Premium ended.
     */
    private function hadPremiumSince(User $user, \DateTimeInterface $since): bool
    {
        return $user->isPremium()
            || ($user->plan_expires_at !== null && $user->plan_expires_at->isAfter($since))
            || $user->subscriptionEvents()->where('action', 'ended')->where('created_at', '>=', $since)->exists();
    }
}
