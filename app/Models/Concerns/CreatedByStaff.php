<?php

namespace App\Models\Concerns;

use App\Models\User;
use App\Support\News;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * For what staff announce to everyone.
 */
trait CreatedByStaff
{
    protected static function bootCreatedByStaff(): void
    {
        static::saved(News::forget(...));
        static::deleted(News::forget(...));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
