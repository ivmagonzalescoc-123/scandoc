<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\SubscriptionEventResource;
use App\Models\SubscriptionEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SubscriptionController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return SubscriptionEventResource::collection(
            SubscriptionEvent::with(['user', 'actor', 'voucher'])->latest('id')->paginate(30)
        );
    }

    /**
     * What customers paid. Vouchers and upgrades by staff count as nothing.
     */
    public function revenue(): JsonResponse
    {
        $purchases = fn () => SubscriptionEvent::where('source', 'purchase');
        $months = [];

        for ($i = 0; $i < 6; $i++) {
            $start = now()->startOfMonth()->subMonths($i);
            $months[] = [
                'month' => $start->format('Y-m'),
                'amount_cents' => (int) $purchases()
                    ->where('created_at', '>=', $start)
                    ->where('created_at', '<', $start->copy()->addMonth())
                    ->sum('amount_cents'),
            ];
        }

        return response()->json([
            'currency' => config('membership.currency'),
            'total_cents' => (int) $purchases()->sum('amount_cents'),
            'purchases' => $purchases()->where('amount_cents', '>', 0)->count(),
            'months' => $months,
        ]);
    }
}
