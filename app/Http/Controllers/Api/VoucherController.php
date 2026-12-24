<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Voucher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VoucherController extends Controller
{
    /**
     * Redeems a voucher for the signed-in user.
     */
    public function redeem(Request $request): UserResource
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:64']]);
        $code = Str::upper(preg_replace('/[\s-]+/', '', $data['code']));
        $user = $request->user();

        DB::transaction(function () use ($code, $user): void {
            $voucher = Voucher::where('code', $code)->lockForUpdate()->first();

            $error = match (true) {
                $voucher === null => 'This voucher code isn’t valid.',
                // Locked to read the latest rows. TiDB could otherwise miss a redemption
                // that just finished, and the unique index would turn it into an error.
                $user->subscriptionEvents()->where('voucher_id', $voucher->id)->lockForUpdate()->first() !== null => 'You have already used this voucher.',
                ! $voucher->isRedeemable() => 'This voucher has expired or has already been used.',
                $user->isPermanentlyPremium() => 'You already have permanent Premium.',
                default => null,
            };

            if ($error !== null) {
                throw ValidationException::withMessages(['code' => [$error]]);
            }

            $voucher->increment('used_count');
            $user->grantPremium($voucher->period, 'voucher', voucher: $voucher);
        });

        return new UserResource($user);
    }
}
