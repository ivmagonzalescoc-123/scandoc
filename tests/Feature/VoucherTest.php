<?php

namespace Tests\Feature;

use App\Enums\PlanPeriod;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VoucherTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_moderator_creates_a_voucher_and_a_user_redeems_it_once(): void
    {
        Sanctum::actingAs(User::factory()->moderator()->create());
        $code = $this->postJson('/api/admin/vouchers', ['period' => 'weekly', 'max_uses' => 2, 'valid_days' => 7])
            ->assertCreated()->assertJsonPath('redeemable', true)->json('code');

        Sanctum::actingAs(User::factory()->create());
        $typed = strtolower(substr($code, 0, 4).'-'.substr($code, 4));
        $this->postJson('/api/voucher', ['code' => $typed])->assertOk()
            ->assertJsonPath('membership.plan', 'premium')->assertJsonPath('membership.period', 'weekly');
        $this->postJson('/api/voucher', ['code' => $code])->assertUnprocessable()
            ->assertJsonPath('errors.code.0', 'You have already used this voucher.');

        $this->assertSame(1, Voucher::sole()->used_count);
    }

    #[DataProvider('unusableVouchers')]
    public function test_unusable_vouchers_are_refused(array $attributes): void
    {
        $voucher = Voucher::factory()->create();
        $voucher->forceFill($attributes)->save();
        Sanctum::actingAs($user = User::factory()->create());

        $this->postJson('/api/voucher', ['code' => $voucher->code])->assertUnprocessable();
        $this->assertFalse($user->fresh()->isPremium());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function unusableVouchers(): array
    {
        return [
            'used up' => [['used_count' => 1]],
            'expired' => [['expires_at' => '2020-01-01 00:00:00']],
            'disabled' => [['disabled_at' => '2020-01-01 00:00:00']],
        ];
    }

    public function test_permanent_vouchers_never_expire_and_later_ones_are_not_wasted(): void
    {
        $permanent = Voucher::factory()->create(['period' => PlanPeriod::Permanent]);
        $monthly = Voucher::factory()->create();
        Sanctum::actingAs($user = User::factory()->create());

        $this->postJson('/api/voucher', ['code' => $permanent->code])->assertOk()->assertJsonPath('membership.expires_at', null);
        $this->travel(5)->years();
        $this->assertTrue($user->fresh()->isPremium());

        $this->postJson('/api/voucher', ['code' => $monthly->code])->assertUnprocessable();
        $this->assertSame(0, $monthly->fresh()->used_count);
    }
}
