<?php

namespace App\Http\Resources;

use App\Models\SubscriptionEvent;
use App\Models\Voucher;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Voucher
 */
class VoucherResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'period' => $this->period->value,
            'max_uses' => $this->max_uses,
            'used_count' => $this->used_count,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'disabled' => $this->disabled_at !== null,
            'redeemable' => $this->isRedeemable(),
            // Who got it, if staff gave it to chosen people instead of sharing the code.
            'given_to' => $this->given
                ? $this->subscriptionEvents->map(fn (SubscriptionEvent $event) => $event->user?->name ?? 'Deleted account')
                : null,
            'created_by' => $this->creator?->name,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
