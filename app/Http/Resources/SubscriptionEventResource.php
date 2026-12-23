<?php

namespace App\Http\Resources;

use App\Models\SubscriptionEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SubscriptionEvent
 */
class SubscriptionEventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user' => ['id' => $this->user_id, 'name' => $this->user?->name, 'email' => $this->user?->email],
            'actor' => $this->actor?->name,
            'voucher' => $this->voucher?->code,
            'action' => $this->action,
            'source' => $this->source,
            'period' => $this->period?->value,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
            'amount_cents' => $this->when($request->user()->isAdmin(), $this->amount_cents),
        ];
    }
}
