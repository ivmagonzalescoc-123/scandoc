<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\PlanPeriod;
use App\Http\Controllers\Controller;
use App\Http\Resources\VoucherResource;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VoucherController extends Controller
{
    /** Letters and digits that are hard to confuse when typed from paper. */
    private const CODE_CHARACTERS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** The most vouchers in one export. */
    private const EXPORT_LIMIT = 5000;

    public function index(Request $request): AnonymousResourceCollection
    {
        $vouchers = $this->matching($request)->paginate(30);
        // Only these name people. A shared code can have thousands of uses.
        $vouchers->getCollection()->where('given', true)->load('subscriptionEvents.user');

        return VoucherResource::collection($vouchers);
    }

    /**
     * Every code that matches, newest first, to save them in one go. Leaves out
     * vouchers given to chosen people, which have no code to share.
     */
    public function export(Request $request): AnonymousResourceCollection
    {
        return VoucherResource::collection($this->matching($request)->where('given', false)->limit(self::EXPORT_LIMIT)->get());
    }

    /**
     * Makes a code to share, or with `user_ids` gives the voucher to those
     * people: their Premium starts right away.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'period' => ['required', Rule::enum(PlanPeriod::class)],
            'max_uses' => ['required_without:user_ids', 'integer', 'between:1,10000'],
            'valid_days' => ['nullable', 'integer', 'between:1,3650'],
            'user_ids' => ['nullable', 'array', 'between:1,100'],
            'user_ids.*' => ['integer', 'distinct', Rule::exists('users', 'id')],
        ]);

        if (isset($data['user_ids'])) {
            return $this->give($request->user(), PlanPeriod::from($data['period']), $data['user_ids']);
        }

        $voucher = new Voucher([
            'code' => $this->newCode(),
            'period' => $data['period'],
            'max_uses' => $data['max_uses'],
            'expires_at' => isset($data['valid_days']) ? now()->addDays((int) $data['valid_days']) : null,
        ]);
        $voucher->creator()->associate($request->user());
        $voucher->save();

        return (new VoucherResource($voucher->refresh()))->response()->setStatusCode(201);
    }

    public function update(Request $request, Voucher $voucher): VoucherResource
    {
        $data = $request->validate(['disabled' => ['required', 'boolean']]);

        $voucher->forceFill(['disabled_at' => $data['disabled'] ? now() : null])->save();

        return new VoucherResource($voucher);
    }

    /**
     * @param  list<int>  $userIds
     */
    private function give(User $staff, PlanPeriod $period, array $userIds): JsonResponse
    {
        $voucher = DB::transaction(function () use ($staff, $period, $userIds): Voucher {
            // Locked in the same order every time, so two gifts can't block each other.
            $people = User::whereIn('id', $userIds)->orderBy('id')->lockForUpdate()->get();

            foreach ($people as $person) {
                abort_unless($staff->canManage($person), 403, "You can’t change the account of {$person->name}.");

                if ($person->isPermanentlyPremium()) {
                    throw ValidationException::withMessages(['user_ids' => ["{$person->name} already has permanent Premium."]]);
                }
            }

            $voucher = new Voucher(['code' => $this->newCode(), 'period' => $period, 'max_uses' => $people->count()]);
            $voucher->forceFill(['used_count' => $people->count(), 'given' => true]);
            $voucher->creator()->associate($staff);
            $voucher->save();

            foreach ($people as $person) {
                $person->grantPremium($period, 'voucher', $staff, $voucher);
            }

            return $voucher;
        });

        return (new VoucherResource($voucher->load('subscriptionEvents.user')))->response()->setStatusCode(201);
    }

    /**
     * @return Builder<Voucher>
     */
    private function matching(Request $request): Builder
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['all', 'active', 'partly_used', 'fully_used', 'given', 'ended'])],
            'period' => ['nullable', Rule::enum(PlanPeriod::class)],
        ]);

        $vouchers = Voucher::with('creator')->latest('id')
            ->when($data['period'] ?? null, fn (Builder $query, string $period) => $query->where('period', $period));

        match ($data['status'] ?? 'all') {
            // Matches Voucher::isRedeemable().
            'active' => $vouchers->whereNull('disabled_at')->whereColumn('used_count', '<', 'max_uses')
                ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now())),
            'partly_used' => $vouchers->where('used_count', '>', 0)->whereColumn('used_count', '<', 'max_uses'),
            'fully_used' => $vouchers->where('given', false)->whereColumn('used_count', '>=', 'max_uses'),
            'given' => $vouchers->where('given', true),
            // Turned off or expired before everyone used it.
            'ended' => $vouchers->whereColumn('used_count', '<', 'max_uses')
                ->where(fn (Builder $query) => $query->whereNotNull('disabled_at')->orWhere('expires_at', '<=', now())),
            default => null,
        };

        return $vouchers;
    }

    private function newCode(): string
    {
        $code = '';

        for ($i = 0; $i < 12; $i++) {
            $code .= self::CODE_CHARACTERS[random_int(0, strlen(self::CODE_CHARACTERS) - 1)];
        }

        return $code;
    }
}
