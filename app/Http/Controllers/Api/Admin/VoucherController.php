<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\PlanPeriod;
use App\Http\Controllers\Controller;
use App\Http\Resources\VoucherResource;
use App\Models\Voucher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class VoucherController extends Controller
{
    /** Letters and digits that are hard to confuse when typed from paper. */
    private const CODE_CHARACTERS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function index(): AnonymousResourceCollection
    {
        return VoucherResource::collection(Voucher::with('creator')->latest('id')->paginate(30));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'period' => ['required', Rule::enum(PlanPeriod::class)],
            'max_uses' => ['required', 'integer', 'between:1,10000'],
            'valid_days' => ['nullable', 'integer', 'between:1,3650'],
        ]);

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

    private function newCode(): string
    {
        $code = '';

        for ($i = 0; $i < 12; $i++) {
            $code .= self::CODE_CHARACTERS[random_int(0, strlen(self::CODE_CHARACTERS) - 1)];
        }

        return $code;
    }
}
