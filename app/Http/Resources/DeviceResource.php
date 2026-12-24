<?php

namespace App\Http\Resources;

use App\Models\Block;
use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Device
 */
class DeviceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'device' => $this->identifier,
            'name' => $this->name,
            'app_version' => $this->app_version,
            'ip' => $this->ip,
            'first_seen_at' => $this->created_at->toIso8601String(),
            'last_seen_at' => $this->last_seen_at->toIso8601String(),
            'block' => Block::active()->where('type', Block::DEVICE)->where('value', $this->identifier)->value('id'),
        ];
    }
}
