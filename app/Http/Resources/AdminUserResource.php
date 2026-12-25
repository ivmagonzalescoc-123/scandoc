<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * An account as staff see it.
 *
 * @mixin User
 */
class AdminUserResource extends UserResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'phone' => $request->user()->canMonitor($this->resource) ? $this->phone : null,
            'email_verified' => $this->email_verified_at !== null,
            'disabled' => $this->disabled_at !== null,
            'main_admin' => $this->isMainAdmin(),
            'last_seen_at' => $request->user()->canMonitor($this->resource) ? $this->last_seen_at?->toIso8601String() : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'can_manage' => $request->user()->canManage($this->resource),
        ];
    }
}
