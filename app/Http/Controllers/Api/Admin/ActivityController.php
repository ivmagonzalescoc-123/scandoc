<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ActivityType;
use App\Http\Controllers\Controller;
use App\Http\Resources\ActivityResource;
use App\Models\Activity;
use App\Models\Block;
use App\Models\Device;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class ActivityController extends Controller
{
    private const DAYS_IN_CHART = 14;

    /**
     * Who signed up and logged in, newest first.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'filter' => ['nullable', Rule::in(['all', 'sign_ups', 'logins', 'failed', 'unusual'])],
        ]);
        $activities = Activity::with('user')->visibleTo($request->user())
            ->when($data['search'] ?? null, function (Builder $query, string $search): void {
                $term = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn (Builder $match) => $match
                    ->whereLike('ip', $term)->orWhereLike('email', $term)->orWhereLike('device_name', $term)
                    ->orWhereHas('user', fn (Builder $user) => $user
                        ->whereLike('name', $term)->orWhereLike('email', $term)->orWhereLike('phone', $term)));
            });

        match ($data['filter'] ?? 'all') {
            'sign_ups' => $activities->where('type', ActivityType::Registered),
            'logins' => $activities->where('type', ActivityType::Login),
            'failed' => $activities->where('type', ActivityType::LoginFailed),
            'unusual' => $activities->where('unusual', true),
            default => null,
        };

        return ActivityResource::collection($activities->latest('id')->paginate(30));
    }

    /**
     * One entry, with who else uses the same phone or address, to judge
     * whether blocking it would hit others.
     */
    public function show(Request $request, int $activity): JsonResponse
    {
        $entry = Activity::with('user')->visibleTo($request->user())->findOrFail($activity);
        $blocks = Block::active()->whereIn('value', array_filter([$entry->ip, $entry->device]))->get();

        return response()->json([
            'activity' => new ActivityResource($entry),
            'accounts_on_address' => Activity::where('ip', $entry->ip)->where('created_at', '>', now()->subDays(30))
                ->whereNotNull('user_id')->distinct()->count('user_id'),
            'accounts_on_device' => $entry->device === null ? 0 : Device::where('identifier', $entry->device)->count(),
            'address_block' => $blocks->firstWhere('type', Block::IP)?->id,
            'device_block' => $blocks->firstWhere('type', Block::DEVICE)?->id,
        ]);
    }

    /**
     * Counts for the last days. The app sends its time zone, so that a day
     * starts at midnight for whoever looks.
     */
    public function summary(Request $request): JsonResponse
    {
        $offset = (int) ($request->validate(['utc_offset' => ['nullable', 'integer', 'between:-720,840']])['utc_offset'] ?? 0);
        $today = now()->addMinutes($offset)->startOfDay()->subMinutes($offset);
        $first = $today->copy()->subDays(self::DAYS_IN_CHART - 1);
        $visible = fn (): Builder => Activity::query()->visibleTo($request->user());

        $perDay = User::where('created_at', '>=', $first)->pluck('created_at')
            ->countBy(fn ($time) => $time->copy()->addMinutes($offset)->toDateString());
        $signUps = [];

        for ($day = 0; $day < self::DAYS_IN_CHART; $day++) {
            $date = $first->copy()->addDays($day)->addMinutes($offset)->toDateString();
            $signUps[] = ['date' => $date, 'count' => $perDay->get($date, 0)];
        }

        return response()->json([
            'sign_ups' => $signUps,
            'logins_today' => $visible()->where('type', ActivityType::Login)->where('created_at', '>=', $today)
                ->distinct()->count('user_id'),
            'active_devices' => Device::where('last_seen_at', '>=', now()->subWeek())->distinct()->count('identifier'),
            'unusual' => $visible()->where('unusual', true)->where('created_at', '>=', now()->subWeek())->count(),
            'blocks' => Block::active()->count(),
            'latest_unusual' => ActivityResource::collection(
                $visible()->with('user')->where('unusual', true)->where('created_at', '>=', now()->subWeek())->latest('id')->limit(5)->get()
            ),
        ]);
    }
}
