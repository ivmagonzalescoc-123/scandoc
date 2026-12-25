<?php

namespace App\Http\Controllers\Api;

use App\Enums\PlanPeriod;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Support\Pricing;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubscriptionController extends Controller
{
    /**
     * Starts or renews Premium.
     *
     * MOCK: this grants Premium without taking payment. Before release, the app
     * must buy through the App Store / Google Play and send the receipt here,
     * and this method must verify that receipt with Apple or Google (or a
     * service such as RevenueCat) before extending the period. Until then it is
     * refused everywhere except local development and tests.
     */
    public function store(Request $request): UserResource
    {
        abort_unless(app()->environment('local', 'testing'), 503, 'Premium can’t be purchased yet. Please try again later.');

        $data = $request->validate([
            'period' => ['required', Rule::in(['monthly', 'yearly'])],
        ]);

        $user = $request->user();
        abort_if($user->isPermanentlyPremium(), 422, 'You already have permanent Premium.');

        $user->grantPremium(
            PlanPeriod::from($data['period']),
            'purchase',
            amountCents: Pricing::for($user)[$data['period']]['price_cents'],
        );

        return new UserResource($user);
    }

    /**
     * Ends Premium immediately.
     */
    public function destroy(Request $request): UserResource
    {
        $user = $request->user();

        $user->endPremium('user');

        return new UserResource($user);
    }
}
