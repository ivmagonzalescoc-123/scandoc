<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\DiscountResource;
use App\Models\Discount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class DiscountController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return DiscountResource::collection(Discount::latest('id')->paginate(30));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'percent' => ['required', 'integer', 'between:1,90'],
            'period' => ['nullable', Rule::in(array_keys(config('membership.price_cents')))],
            'first_time_only' => ['required', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:now', 'after:starts_at'],
        ], ['ends_at.after' => 'The last day must be today or later.']);

        foreach (['starts_at', 'ends_at'] as $date) {
            $data[$date] = isset($data[$date]) ? Carbon::parse($data[$date])->utc() : null;
        }

        $discount = new Discount($data);
        $discount->creator()->associate($request->user());
        $discount->save();

        return (new DiscountResource($discount))->response()->setStatusCode(201);
    }

    public function update(Request $request, Discount $discount): DiscountResource
    {
        $data = $request->validate(['disabled' => ['required', 'boolean']]);
        $discount->forceFill(['disabled_at' => $data['disabled'] ? now() : null])->save();

        return new DiscountResource($discount);
    }

    public function destroy(Discount $discount): Response
    {
        $discount->delete();

        return response()->noContent();
    }
}
