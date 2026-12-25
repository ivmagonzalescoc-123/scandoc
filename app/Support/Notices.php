<?php

namespace App\Support;

use App\Enums\ActivityType;
use App\Enums\PlanPeriod;
use App\Models\Activity;
use App\Models\SubscriptionEvent;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * What people should know about their own account: every change to their
 * Premium, and signs that someone else is in the account. Made from what is
 * recorded anyway, so nothing extra is stored and nothing can be missed.
 *
 * The app writes the date in place of {date}, in the phone's own time zone.
 */
class Notices
{
    private const DAYS = 90;

    private const MOST = 30;

    /** How long before the end of Premium it is announced. */
    private const DAYS_BEFORE_END = 3;

    /** What the app opens when the notice is tapped. */
    private const PLANS = 'plans';

    private const LOGINS = 'logins';

    /**
     * Newest first.
     *
     * @return list<array{id: string, kind: string, title: string, body: string, date: ?string, open: ?string, created_at: string}>
     */
    public static function for(User $user, ?string $thisPhone): array
    {
        return collect([...self::premium($user), ...self::ending($user), ...self::security($user, $thisPhone)])
            ->sortByDesc('created_at')->take(self::MOST)
            ->map(fn (array $notice) => [
                ...$notice,
                'date' => $notice['date']?->toIso8601String(),
                'created_at' => $notice['created_at']->toIso8601String(),
            ])->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function premium(User $user): array
    {
        return $user->subscriptionEvents()->where('created_at', '>', now()->subDays(self::DAYS))
            ->latest('id')->limit(self::MOST)->get()
            ->map(function (SubscriptionEvent $event): array {
                $plan = $event->period === PlanPeriod::Permanent
                    ? 'Your Premium never expires.'
                    : "Your {$event->period?->value} Premium is active until {date}.";
                [$title, $body] = match (true) {
                    $event->action === 'ended' && $event->source === 'user' => ['Premium cancelled', 'You cancelled your Premium. Your documents stay on your phone.'],
                    $event->action === 'ended' => ['Premium ended', 'The ScanDoc team ended your Premium. Contact us if you think this is a mistake. Your documents stay on your phone.'],
                    $event->source === 'purchase' => ['Premium bought', 'You paid ₱'.number_format($event->amount_cents / 100).'. '.$plan],
                    // Someone else did it: staff gave it, with or without a voucher.
                    $event->actor_id !== null => ['You received Premium', 'The ScanDoc team gave you Premium. '.$plan],
                    default => ['Voucher redeemed', $plan],
                };

                return self::notice("premium-{$event->id}", 'premium', $title, $body, $event->created_at, $event->expires_at,
                    $event->action === 'ended' ? self::PLANS : null);
            })->all();
    }

    /**
     * Nothing is recorded when time runs out, so this looks at the end date.
     *
     * @return list<array<string, mixed>>
     */
    private static function ending(User $user): array
    {
        $end = $user->plan_expires_at;

        if ($end === null || $user->isPermanentlyPremium() || $end->isBefore(now()->subDays(self::DAYS))) {
            return [];
        }

        if ($end->isPast()) {
            return [self::notice("ended-{$end->timestamp}", 'premium', 'Your Premium has ended',
                'It ended on {date}. Get a new voucher to continue. Your documents stay on your phone.', $end, $end, self::PLANS)];
        }

        $announced = $end->copy()->subDays(self::DAYS_BEFORE_END);

        return $announced->isFuture() ? [] : [self::notice("ending-{$end->timestamp}", 'premium', 'Your Premium ends soon',
            'It ends on {date}. Get a new voucher to continue; the days you have left are kept.', $announced, $end, self::PLANS)];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function security(User $user, ?string $thisPhone): array
    {
        $phones = $user->devices()->get(['identifier', 'created_at']);

        return $user->activities()
            ->whereIn('type', [ActivityType::Login, ActivityType::PasswordGuessing, ActivityType::PasswordChanged])
            ->where('created_at', '>', now()->subDays(self::DAYS))->latest('id')->limit(100)->get()
            // Whoever just logged in on this phone knows about it.
            ->filter(fn (Activity $entry) => $entry->type !== ActivityType::Login
                || (($thisPhone === null || $entry->device !== $thisPhone) && $entry->isOnNewPhone($phones)))
            ->map(function (Activity $entry): array {
                [$title, $body] = match ($entry->type) {
                    ActivityType::PasswordGuessing => ['Someone may be guessing your password', 'Many wrong passwords were entered in one hour. If that wasn’t you, choose a longer password that you use nowhere else.'],
                    ActivityType::PasswordChanged => ['Your password was changed', 'Every other phone was logged out. If that wasn’t you, choose a new password now.'],
                    default => ['Login on a new phone', ($entry->device_name ?? 'An unknown phone').' logged in to your account. If that wasn’t you, change your password now.'],
                };

                return self::notice("security-{$entry->id}", 'security', $title, $body, $entry->created_at, null, self::LOGINS);
            })->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private static function notice(string $id, string $kind, string $title, string $body, Carbon $at, ?Carbon $date, ?string $open): array
    {
        return ['id' => $id, 'kind' => $kind, 'title' => $title, 'body' => $body, 'date' => $date, 'open' => $open, 'created_at' => $at];
    }
}
