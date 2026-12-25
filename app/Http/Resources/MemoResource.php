<?php

namespace App\Http\Resources;

use App\Models\Memo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Memo
 */
class MemoResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'body' => $this->body,
            // Null if they are not staff anymore.
            'from' => $this->creator?->isStaff() ? $this->creator->role->value : null,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
