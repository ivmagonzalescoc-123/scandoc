<?php

namespace Database\Factories;

use App\Enums\PlanPeriod;
use App\Models\Voucher;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Voucher>
 */
class VoucherFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => Str::upper(Str::random(12)),
            'period' => PlanPeriod::Monthly,
            'max_uses' => 1,
        ];
    }
}
