<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The shape the mobile app caches for offline use.
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $premium = $this->isPremium();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'email' => $this->email,
            'phone' => $this->phone,
            'terms_accepted' => $this->hasAcceptedTerms(),
            'role' => $this->role->value,
            'avatar_version' => $this->avatar_version,
            'membership' => [
                'plan' => $premium ? 'premium' : 'free',
                'period' => $premium ? $this->plan_period : null,
                'expires_at' => $premium ? $this->plan_expires_at?->toIso8601String() : null,
            ],
        ];
    }
}
