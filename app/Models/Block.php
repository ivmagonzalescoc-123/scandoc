<?php

namespace App\Models;

use App\Support\Visitor;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A phone or internet address that can't use accounts. To block an account,
 * staff disable it instead.
 */
#[Fillable(['type', 'value', 'label', 'expires_at'])]
class Block extends Model
{
    public const IP = 'ip';

    public const DEVICE = 'device';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where(fn (Builder $end) => $end->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /**
     * The block that applies to a visitor. A blocked phone counts before a
     * blocked address, which other people may share.
     */
    public static function for(Visitor $visitor): ?self
    {
        return self::active()
            ->where(fn (Builder $match) => $match
                ->where(fn (Builder $ip) => $ip->where('type', self::IP)->where('value', $visitor->ip))
                ->orWhere(fn (Builder $device) => $device->where('type', self::DEVICE)->where('value', (string) $visitor->device)))
            ->get()
            ->sortBy('type')
            ->first();
    }
}
