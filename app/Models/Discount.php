<?php

namespace App\Models;

use App\Models\Concerns\CreatedByStaff;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Lowers the price of a plan, or of every plan when it has no period.
 */
#[Fillable(['name', 'percent', 'period', 'first_time_only', 'starts_at', 'ends_at'])]
class Discount extends Model
{
    use CreatedByStaff;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'percent' => 'integer',
            'first_time_only' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('disabled_at')
            ->where(fn (Builder $start) => $start->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $end) => $end->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    /**
     * @return 'off'|'planned'|'active'|'ended'
     */
    public function status(): string
    {
        return match (true) {
            $this->disabled_at !== null => 'off',
            $this->ends_at?->isPast() === true => 'ended',
            $this->starts_at?->isFuture() === true => 'planned',
            default => 'active',
        };
    }
}
