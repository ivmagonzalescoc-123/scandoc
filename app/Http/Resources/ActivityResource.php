<?php

namespace App\Http\Resources;

use App\Models\Activity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Activity
 */
class ActivityResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'unusual' => $this->unusual,
            'user' => $this->user === null ? null : ['id' => $this->user->id, 'name' => $this->user->name],
            'email' => $this->user?->email ?? $this->email,
            'ip' => $this->ip,
            'device' => $this->device,
            'device_name' => $this->device_name,
            'app_version' => $this->app_version,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
