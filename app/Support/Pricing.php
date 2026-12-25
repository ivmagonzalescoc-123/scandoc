<?php

namespace App\Support;

use App\Enums\PlanPeriod;
use App\Models\User;
use Illuminate\Support\Arr;

/**
 * What Premium costs now, with the discounts staff made.
 */
class Pricing
{
    /**
     * The prices for one person, or for someone new without an account. The
     * largest discount counts; they don't add up.
     *
     * @return array<string, array{full_cents: int, price_cents: int, percent: int, offer: ?string, ends_at: ?string}>
     */
    public static function for(?User $user): array
    {
        $firstTime = self::isFirstTime($user);
        $discounts = array_filter(News::shared()['discounts'], fn (array $discount) => $firstTime || ! $discount['first_time_only']);
        $prices = [];

        foreach (config('membership.price_cents') as $period => $full) {
            // The largest one comes first.
            $best = Arr::first($discounts, fn (array $discount) => in_array($discount['period'], [null, $period], true));

            $prices[$period] = [
                'full_cents' => $full,
                // In whole pesos.
                'price_cents' => $best === null ? $full : (int) round($full * (100 - $best['percent']) / 10000) * 100,
                'percent' => $best['percent'] ?? 0,
                'offer' => $best['name'] ?? null,
                'ends_at' => $best['ends_at'] ?? null,
            ];
        }

        return $prices;
    }

    /**
     * Whether someone never had a paid plan. A free week to try it doesn't count.
     */
    public static function isFirstTime(?User $user): bool
    {
        return $user === null || $user->subscriptionEvents()->where('action', 'granted')
            ->whereIn('period', [PlanPeriod::Monthly, PlanPeriod::Yearly, PlanPeriod::Permanent])->doesntExist();
    }
}
