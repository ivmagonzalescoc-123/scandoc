<?php

namespace App\Models;

use App\Models\Concerns\CreatedByStaff;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A promotion picture on the home page. Kept in the database, as a base64 JPEG,
 * because hosts without a permanent disk would lose files.
 */
#[Fillable(['image', 'width', 'height', 'link', 'ends_at'])]
class Banner extends Model
{
    use CreatedByStaff;

    /** Everything but the picture, which lists don't need. */
    public const DETAILS = ['id', 'width', 'height', 'link', 'ends_at', 'created_by', 'created_at'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
            'ends_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where(fn (Builder $end) => $end->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }
}
