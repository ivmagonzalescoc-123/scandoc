<?php

namespace App\Enums;

use Illuminate\Support\Carbon;

enum PlanPeriod: string
{
    case Weekly = 'weekly';
    case Monthly = 'monthly';
    case Yearly = 'yearly';
    case Permanent = 'permanent';

    /**
     * When a period starting at the given time ends, or null if it never does.
     */
    public function endsAfter(Carbon $start): ?Carbon
    {
        return match ($this) {
            self::Weekly => $start->copy()->addWeek(),
            self::Monthly => $start->copy()->addMonth(),
            self::Yearly => $start->copy()->addYear(),
            self::Permanent => null,
        };
    }
}
