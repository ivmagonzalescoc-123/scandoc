<?php

namespace App\Support;

use App\Http\Resources\BannerResource;
use App\Http\Resources\MemoResource;
use App\Http\Resources\ReleaseResource;
use App\Models\Banner;
use App\Models\Discount;
use App\Models\Memo;
use App\Models\Release;
use Illuminate\Support\Facades\Cache;

/**
 * What every phone gets when the app opens. It is the same for everyone, so it
 * is remembered for a minute instead of read from the database each time.
 */
class News
{
    private const KEY = 'news';

    private const SECONDS = 60;

    /**
     * @return array{discounts: list<array<string, mixed>>, memos: list<array<string, mixed>>, banners: list<array<string, mixed>>, release: ?array<string, mixed>}
     */
    public static function shared(): array
    {
        return Cache::remember(self::KEY, self::SECONDS, function (): array {
            $release = Release::latest('id')->first();

            return [
                'discounts' => Discount::active()->orderByDesc('percent')->orderBy('id')->get()
                    ->map(fn (Discount $discount) => [
                        ...$discount->only(['name', 'percent', 'period', 'first_time_only']),
                        'ends_at' => $discount->ends_at?->toIso8601String(),
                    ])->all(),
                'memos' => MemoResource::collection(Memo::with('creator')->latest('id')->limit(20)->get())->resolve(),
                'banners' => BannerResource::collection(Banner::active()->latest('id')->limit(5)->get(Banner::DETAILS))->resolve(),
                'release' => $release === null ? null : (new ReleaseResource($release))->resolve(),
            ];
        });
    }

    /**
     * Called when staff change something, so everyone sees it right away.
     */
    public static function forget(): void
    {
        Cache::forget(self::KEY);
    }
}
