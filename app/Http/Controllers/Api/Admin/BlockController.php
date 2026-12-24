<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\BlockResource;
use App\Models\Activity;
use App\Models\Block;
use App\Models\Device;
use App\Support\Visitor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BlockController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return BlockResource::collection(Block::active()->with('creator')->latest('id')->paginate(30));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in([Block::IP, Block::DEVICE])],
            'value' => ['required', 'string', $request->input('type') === Block::IP ? 'ip' : 'regex:/^[a-f0-9]{64}$/'],
            'days' => ['nullable', 'integer', 'between:1,365'],
        ]);

        if ($this->isUsedByStaff($data['type'], $data['value'], Visitor::from($request))) {
            throw ValidationException::withMessages([
                'value' => ['An admin or moderator uses this '.($data['type'] === Block::IP ? 'address' : 'phone').', so it can’t be blocked.'],
            ]);
        }

        $block = Block::firstOrNew(['type' => $data['type'], 'value' => $data['value']]);
        $block->fill([
            'label' => $data['type'] === Block::DEVICE
                ? Device::where('identifier', $data['value'])->latest('last_seen_at')->value('name')
                : null,
            'expires_at' => isset($data['days']) ? now()->addDays((int) $data['days']) : null,
        ]);
        $block->creator()->associate($request->user());
        $block->save();

        return (new BlockResource($block))->response()->setStatusCode(201);
    }

    public function destroy(Block $block): Response
    {
        $block->delete();

        return response()->noContent();
    }

    private function isUsedByStaff(string $type, string $value, Visitor $visitor): bool
    {
        $isStaff = fn (Builder $user) => $user->where('role', '!=', UserRole::User);
        $column = $type === Block::IP ? 'ip' : 'identifier';

        return $value === ($type === Block::IP ? $visitor->ip : $visitor->device)
            || Device::where($column, $value)->whereHas('user', $isStaff)->exists()
            || ($type === Block::IP && Activity::where('ip', $value)->where('created_at', '>', now()->subDays(30))
                ->whereHas('user', $isStaff)->exists());
    }
}
