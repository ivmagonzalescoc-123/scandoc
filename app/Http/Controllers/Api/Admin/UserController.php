<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\PlanPeriod;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\ActivityResource;
use App\Http\Resources\AdminUserResource;
use App\Http\Resources\DeviceResource;
use App\Http\Resources\SubscriptionEventResource;
use App\Models\Activity;
use App\Models\User;
use App\Support\Pricing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Random\Randomizer;

class UserController extends Controller
{
    /** Letters and digits that are hard to confuse when copied by hand. */
    private const PASSWORD_CHARACTERS = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';

    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'group' => ['nullable', Rule::in(['members', 'staff'])],
            'filter' => ['nullable', Rule::in(['all', 'premium', 'free', 'disabled', 'staff'])],
            'sort' => ['nullable', Rule::in(['registered', 'last_seen'])],
        ]);

        $users = User::query()
            ->when($data['search'] ?? null, function (Builder $query, string $search): void {
                $term = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn (Builder $match) => $match->whereLike('name', $term)->orWhereLike('email', $term)->orWhereLike('phone', $term));
            });

        match ($data['filter'] ?? 'all') {
            'premium' => $users->where(fn (Builder $query) => $this->wherePremium($query)),
            'free' => $users->whereNot(fn (Builder $query) => $this->wherePremium($query)),
            'disabled' => $users->whereNotNull('disabled_at'),
            'staff' => $users->whereIn('role', [UserRole::Admin, UserRole::Moderator]),
            default => null,
        };

        match ($data['group'] ?? null) {
            'members' => $users->where('role', UserRole::User),
            'staff' => $users->where('role', '!=', UserRole::User),
            default => null,
        };

        // Accounts that were never used come last.
        if (($data['sort'] ?? null) === 'last_seen') {
            $users->latest('last_seen_at');
        }

        return AdminUserResource::collection($users->latest('id')->paginate(30));
    }

    public function overview(Request $request): JsonResponse
    {
        return response()->json([
            'users' => User::count(),
            'new_this_week' => User::where('created_at', '>=', now()->subWeek())->count(),
            'premium' => User::where(fn (Builder $query) => $this->wherePremium($query))->count(),
            'disabled' => User::whereNotNull('disabled_at')->count(),
            'unusual' => Activity::visibleTo($request->user())->where('unusual', true)
                ->where('created_at', '>=', now()->subWeek())->count(),
        ]);
    }

    public function show(Request $request, User $user): JsonResponse
    {
        $visible = $request->user()->canMonitor($user);

        return response()->json([
            'user' => new AdminUserResource($user),
            'prices' => Pricing::for($user),
            'events' => SubscriptionEventResource::collection(
                $user->subscriptionEvents()->with(['user', 'actor', 'voucher'])->latest('id')->limit(20)->get()
            ),
            'devices' => DeviceResource::collection($visible ? $user->devices()->latest('last_seen_at')->limit(10)->get() : []),
            'activities' => ActivityResource::collection($visible ? $user->activities()->with('user')->latest('id')->limit(10)->get() : []),
        ]);
    }

    /**
     * Creates an account with any role. Admins only.
     */
    public function store(Request $request): JsonResponse
    {
        $forStaff = in_array($request->input('role'), [UserRole::Admin->value, UserRole::Moderator->value], true);
        $data = $request->validate([
            ...User::nameRules(),
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::defaults(), $forStaff ? 'min:12' : 'min:8'],
            'role' => ['required', Rule::enum(UserRole::class)],
        ], User::NAME_MESSAGES);

        $user = new User(['email' => $data['email'], 'password' => $data['password']]);
        $user->fillName($data)->forceFill(['role' => $data['role']])->save();

        return (new AdminUserResource($user))->response()->setStatusCode(201);
    }

    /**
     * Changes someone's name. Their email stays theirs to log in with.
     */
    public function update(Request $request, User $user): AdminUserResource
    {
        $this->authorizeManaging($request, $user);
        $user->fillName($request->validate(User::nameRules(), User::NAME_MESSAGES))->save();

        return new AdminUserResource($user);
    }

    /**
     * Replaces a forgotten password with a random one, shown only in this
     * response, and logs the user out everywhere.
     */
    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $this->authorizeManaging($request, $user);

        $password = (new Randomizer)->getBytesFromString(self::PASSWORD_CHARACTERS, 12);

        DB::transaction(function () use ($user, $password): void {
            $user->update(['password' => $password]);
            $user->tokens()->delete();
        });

        return response()->json(['password' => $password])->header('Cache-Control', 'no-store');
    }

    public function updateStatus(Request $request, User $user): AdminUserResource
    {
        $data = $request->validate(['disabled' => ['required', 'boolean']]);
        $this->authorizeManaging($request, $user);

        DB::transaction(function () use ($user, $data): void {
            $user->forceFill(['disabled_at' => $data['disabled'] ? now() : null])->save();

            if ($data['disabled']) {
                $user->tokens()->delete();
            }
        });

        return new AdminUserResource($user);
    }

    /**
     * Upgrades, extends or ends someone's Premium.
     */
    public function updateMembership(Request $request, User $user): AdminUserResource
    {
        $data = $request->validate([
            'plan' => ['required', Rule::in(['free', ...array_column(PlanPeriod::cases(), 'value')])],
        ]);
        $this->authorizeManaging($request, $user);

        if ($data['plan'] === 'free') {
            $user->endPremium('staff', $request->user());
        } else {
            $user->grantPremium(PlanPeriod::from($data['plan']), 'staff', $request->user());
        }

        return new AdminUserResource($user);
    }

    /**
     * Admins only. Nobody can change their own role, so an admin always remains.
     */
    public function updateRole(Request $request, User $user): AdminUserResource
    {
        $data = $request->validate(['role' => ['required', Rule::enum(UserRole::class)]]);
        $this->authorizeManaging($request, $user);

        $user->forceFill(['role' => $data['role']])->save();

        return new AdminUserResource($user);
    }

    private function authorizeManaging(Request $request, User $user): void
    {
        abort_unless($request->user()->canManage($user), 403, 'You can’t change this account.');
    }

    /**
     * Matches User::isPremium(). The null check keeps this usable inside NOT.
     *
     * @param  Builder<User>  $query
     */
    private function wherePremium(Builder $query): void
    {
        $query->where(fn (Builder $plan) => $plan->whereNotNull('plan_period')->where('plan_period', PlanPeriod::Permanent->value))
            ->orWhere(fn (Builder $plan) => $plan->whereNotNull('plan_expires_at')->where('plan_expires_at', '>', now()));
    }
}
