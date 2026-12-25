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

    public function test_staff_filter_vouchers_and_export_what_they_see(): void
    {
        $make = function (string $code, array $attributes = []): void {
            Voucher::factory()->create(['code' => $code])->forceFill($attributes)->save();
        };
        $make('NEW');
        $make('YEARLY', ['period' => PlanPeriod::Yearly]);
        $make('PARTLY', ['max_uses' => 3, 'used_count' => 1]);
        $make('FULL', ['used_count' => 1]);
        $make('FULLOFF', ['used_count' => 1, 'disabled_at' => now()]);
        $make('OFF', ['disabled_at' => now()]);
        $make('EXPIRED', ['expires_at' => now()->subDay()]);
        Sanctum::actingAs(User::factory()->moderator()->create());

        $expected = [
            '' => ['EXPIRED', 'OFF', 'FULLOFF', 'FULL', 'PARTLY', 'YEARLY', 'NEW'],
            '?status=active' => ['PARTLY', 'YEARLY', 'NEW'],
            '?status=active&period=monthly' => ['PARTLY', 'NEW'],
            '?status=partly_used' => ['PARTLY'],
            '?status=fully_used' => ['FULLOFF', 'FULL'],
            '?status=ended' => ['EXPIRED', 'OFF'],
            '?period=yearly' => ['YEARLY'],
        ];

        foreach ($expected as $query => $codes) {
            $this->assertSame($codes, $this->getJson('/api/admin/vouchers'.$query)->assertOk()->json('data.*.code'), $query);
            $this->assertSame($codes, $this->getJson('/api/admin/vouchers/export'.$query)->assertOk()->json('*.code'), $query);
        }

        $this->getJson('/api/admin/vouchers?status=lost')->assertUnprocessable();
    }

    public function test_staff_give_a_voucher_to_chosen_people_and_their_premium_starts_right_away(): void
    {
        $free = User::factory()->create(['name' => 'Ana Cruz']);
        $paying = User::factory()->create(['name' => 'Ben Reyes']);
        $paying->grantPremium(PlanPeriod::Monthly, 'staff');
        $until = $paying->plan_expires_at;
        $other = User::factory()->create();
        Sanctum::actingAs(User::factory()->moderator()->create(['name' => 'Mod']));

        $this->postJson('/api/admin/vouchers', ['period' => 'yearly', 'user_ids' => [$paying->id, $free->id]])
            ->assertCreated()->assertJsonPath('redeemable', false)->assertJsonPath('used_count', 2)
            ->assertJsonPath('given_to', ['Ana Cruz', 'Ben Reyes']);

        $this->assertTrue($free->fresh()->isPremium());
        // Added to the time that was left.
        $this->assertTrue($paying->fresh()->plan_expires_at->equalTo($until->copy()->addYear()));
        $this->assertFalse($other->fresh()->isPremium());

        $this->getJson('/api/admin/vouchers?status=given')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.given_to', ['Ana Cruz', 'Ben Reyes']);
        $this->getJson('/api/admin/vouchers?status=fully_used')->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/vouchers/export')->assertJsonCount(0);
        $this->getJson('/api/admin/users/'.$free->id)->assertJsonPath('events.0.actor', 'Mod')
            ->assertJsonPath('events.0.source', 'voucher');

        // The code can't be used by anyone else.
        Sanctum::actingAs($other);
        $this->postJson('/api/voucher', ['code' => Voucher::sole()->code])->assertUnprocessable();
    }

    public function test_a_voucher_is_given_to_everyone_chosen_or_to_nobody(): void
    {
        $ana = User::factory()->create();
        $permanent = User::factory()->create(['name' => 'Ben']);
        $permanent->grantPremium(PlanPeriod::Permanent, 'staff');
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs(User::factory()->moderator()->create());
        $give = fn (array $ids) => $this->postJson('/api/admin/vouchers', ['period' => 'weekly', 'user_ids' => $ids]);

        $give([$ana->id, $permanent->id])->assertUnprocessable()
            ->assertJsonPath('errors.user_ids.0', 'Ben already has permanent Premium.');
        $give([$ana->id, $admin->id])->assertForbidden();
        $give([$ana->id, 9999])->assertUnprocessable();
        $give([$ana->id, $ana->id])->assertUnprocessable();
        $give([])->assertUnprocessable();
        $this->postJson('/api/admin/vouchers', ['period' => 'weekly'])->assertUnprocessable();

        $this->assertFalse($ana->fresh()->isPremium());
        $this->assertSame(0, Voucher::count());
    }

    public function test_an_export_has_more_than_one_page_and_is_for_staff_only(): void
    {
        Voucher::factory()->count(35)->create();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/vouchers/export')->assertForbidden();

        Sanctum::actingAs(User::factory()->moderator()->create());
        $this->getJson('/api/admin/vouchers')->assertOk()->assertJsonCount(30, 'data')->assertJsonPath('meta.total', 35);
        $this->getJson('/api/admin/vouchers/export')->assertOk()->assertJsonCount(35);
    }
}
