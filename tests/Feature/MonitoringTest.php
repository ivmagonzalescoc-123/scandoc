<?php

namespace Tests\Feature;

use App\Enums\PlanPeriod;
use App\Models\Activity;
use App\Models\Block;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MonitoringTest extends TestCase
{
    use RefreshDatabase;

    private function login(User $user, array $phone, string $password = 'password'): TestResponse
    {
        return $this->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => $password, 'device_name' => 'x', 'terms_version' => config('membership.terms_version'),
        ], $phone);
    }

    private function open(User $user, array $phone): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('x')->plainTextToken)->getJson('/api/me', $phone);
    }

    private function unusual(): array
    {
        return Activity::where('unusual', true)->pluck('type')->map->value->all();
    }

    public function test_staff_see_who_signs_up_and_logs_in(): void
    {
        $this->postJson('/api/auth/register', $this->signUp(), $this->phone())->assertCreated();
        $ana = User::sole();
        $this->login($ana, $this->phone(), 'secret-pass')->assertOk();
        $this->login($ana, $this->phone(), 'wrong')->assertUnprocessable();
        $this->travel(1)->days();
        Sanctum::actingAs(User::factory()->moderator()->create());

        $list = $this->getJson('/api/admin/activity')->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.2.type', 'registered')->assertJsonPath('data.2.user.name', 'Ana Cruz')
            ->assertJsonPath('data.2.ip', '112.198.1.1')->assertJsonPath('data.2.device_name', 'Samsung SM-A546E, Android 14');
        foreach (['sign_ups' => 1, 'logins' => 1, 'failed' => 1, 'unusual' => 0] as $filter => $count) {
            $this->getJson("/api/admin/activity?filter=$filter")->assertJsonCount($count, 'data');
        }
        foreach (['Cruz' => 3, '112.198' => 3, '+63917' => 3, 'nobody' => 0] as $search => $count) {
            $this->getJson('/api/admin/activity?'.http_build_query(['search' => $search]))->assertJsonCount($count, 'data');
        }
        $this->getJson('/api/admin/activity/'.$list->json('data.0.id'))->assertOk()
            ->assertJsonPath('accounts_on_address', 1)->assertJsonPath('accounts_on_device', 1)->assertJsonPath('device_block', null);
        $this->getJson('/api/admin/activity/summary?utc_offset=480')->assertOk()
            ->assertJsonCount(14, 'sign_ups')->assertJsonPath('logins_today', 0)->assertJsonPath('active_devices', 1);
        $this->getJson("/api/admin/users/{$ana->id}")->assertOk()->assertJsonPath('user.phone', '+639171234567')
            ->assertJsonPath('user.email_verified', false)->assertJsonPath('devices.0.ip', '112.198.1.1')->assertJsonCount(3, 'activities');
    }

    public function test_days_start_at_midnight_for_whoever_looks(): void
    {
        $this->travelTo('2026-12-24 17:00:00');
        User::factory()->create();
        $this->travelTo('2026-12-24 15:00:00');
        User::factory()->create();
        $this->travelTo('2026-12-24 18:00:00');
        Sanctum::actingAs(User::factory()->admin()->create(['created_at' => '2020-01-01']));

        $manila = $this->getJson('/api/admin/activity/summary?utc_offset=480')->json('sign_ups');
        $this->assertSame([['date' => '2026-12-24', 'count' => 1], ['date' => '2026-12-25', 'count' => 1]], array_slice($manila, -2));
        $this->assertSame(['date' => '2026-12-24', 'count' => 2], last($this->getJson('/api/admin/activity/summary')->json('sign_ups')));
    }

    public function test_moderators_do_not_see_other_staff(): void
    {
        $admin = User::factory()->admin()->create();
        $admin->forceFill(['phone' => '+639170000000'])->save();
        $this->login($admin, $this->phone())->assertOk();
        $entry = Activity::sole();
        Sanctum::actingAs(User::factory()->moderator()->create());

        $this->getJson('/api/admin/activity')->assertJsonCount(0, 'data');
        $this->getJson("/api/admin/activity/{$entry->id}")->assertNotFound();
        $this->getJson("/api/admin/users/{$admin->id}")->assertJsonPath('user.phone', null)
            ->assertJsonCount(0, 'devices')->assertJsonCount(0, 'activities');
    }

    public function test_a_changed_app_is_noticed_once_a_day(): void
    {
        $user = User::factory()->create();
        $this->open($user, $this->phone())->assertOk();
        $this->assertSame([], $this->unusual());

        $this->open($user, $this->phone('a', ['X-App-Signature' => str_repeat('b', 64)]))->assertOk();
        $this->open($user, $this->phone('a', ['X-App-Signature' => '']))->assertOk();
        $this->assertSame(['modified_app'], $this->unusual());
        $this->travel(25)->hours();
        $this->open($user, $this->phone('a', ['X-App-Signature' => '']))->assertOk();
        $this->assertCount(2, $this->unusual());
    }

    public function test_premium_use_without_premium_is_noticed(): void
    {
        $user = User::factory()->create();
        $this->open($user, $this->phone('a', ['X-Premium-Uses' => '0']));
        $this->travel(1)->hours();
        $this->open($user, $this->phone('a', ['X-Premium-Uses' => '4']));
        $this->assertSame(['premium_without_access'], $this->unusual());
        $this->assertSame(4, Device::sole()->premium_uses);
    }

    public function test_honest_premium_use_is_not_unusual(): void
    {
        $paid = User::factory()->create();
        $paid->grantPremium(PlanPeriod::Weekly, 'voucher');
        $this->open($paid, $this->phone('a', ['X-Premium-Uses' => '3']));
        // Used offline until it ended, reported afterwards.
        $this->travel(8)->days();
        $this->open($paid, $this->phone('a', ['X-Premium-Uses' => '9']));

        $ended = User::factory()->create();
        $ended->grantPremium(PlanPeriod::Permanent, 'staff');
        $this->open($ended, $this->phone('b', ['X-Premium-Uses' => '1']));
        $ended->refresh()->endPremium('staff');
        $this->travel(1)->hours();
        $this->open($ended, $this->phone('b', ['X-Premium-Uses' => '2']));

        $this->open(User::factory()->moderator()->create(), $this->phone('c', ['X-Premium-Uses' => '5', 'X-App-Signature' => 'dev']));
        $this->assertSame([], $this->unusual());

        // After that, nothing excuses it.
        $this->travel(1)->hours();
        $this->open($ended, $this->phone('b', ['X-Premium-Uses' => '3']));
        $this->assertSame(['premium_without_access'], $this->unusual());
    }

    public function test_several_accounts_and_password_guessing_are_noticed(): void
    {
        foreach (User::factory()->count(3)->create() as $user) {
            $this->login($user, $this->phone())->assertOk();
        }
        $this->assertSame(['many_accounts'], $this->unusual());

        for ($try = 1; $try <= 10; $try++) {
            $this->login($user, $this->phone('d', ['CF-Connecting-IP' => "10.0.0.$try"]), 'wrong');
            $this->travel(2)->minutes();
        }
        $this->assertSame(['many_accounts', 'password_guessing'], $this->unusual());
    }

    public function test_people_see_their_own_logins_and_which_phone_is_new(): void
    {
        $ana = User::factory()->create();
        $this->login($ana, $this->phone('a'))->assertOk();
        $this->travel(1)->days();
        $this->login($ana, $this->phone('a'))->assertOk();
        $this->login($ana, $this->phone('b', ['X-Device-Name' => 'Oppo A18', 'CF-Connecting-IP' => '10.0.0.2']), 'wrong')->assertUnprocessable();
        $this->login($ana, $this->phone('b', ['X-Device-Name' => 'Oppo A18', 'CF-Connecting-IP' => '10.0.0.2']))->assertOk();
        $this->travel(1)->hours();
        $this->login($ana, $this->phone('b'))->assertOk();
        // Without saying which phone it is, so not with the real app.
        $this->login($ana, ['CF-Connecting-IP' => '10.0.0.3'])->assertOk();
        $this->login(User::factory()->create(), $this->phone('a'))->assertOk();

        $this->app['auth']->forgetGuards();
        $logins = $this->withToken($ana->createToken('x')->plainTextToken)->getJson('/api/me/logins', $this->phone('a'))
            ->assertOk()->assertJsonPath('meta.total', 6)->assertJsonMissingPath('data.0.device');
        $this->assertSame([
            ['login', true, false, null],
            ['login', false, false, 'Samsung SM-A546E, Android 14'],
            ['login', true, false, 'Oppo A18'],
            ['login_failed', false, false, 'Oppo A18'],
            ['login', false, true, 'Samsung SM-A546E, Android 14'],
            ['login', false, true, 'Samsung SM-A546E, Android 14'],
        ], array_map(fn (array $l) => [$l['type'], $l['new_phone'], $l['this_phone'], $l['device_name']], $logins->json('data')));
        $logins->assertJsonPath('data.2.ip', '10.0.0.2');
    }

    public function test_people_see_password_guessing_but_not_what_staff_look_for(): void
    {
        $eve = User::factory()->create();
        $this->open($eve, $this->phone('a', ['X-App-Signature' => 'changed', 'X-Premium-Uses' => '0']))->assertOk();
        $this->travel(1)->hours();
        $this->open($eve, $this->phone('a', ['X-App-Signature' => 'changed', 'X-Premium-Uses' => '9']))->assertOk();
        $this->assertSame(['modified_app', 'premium_without_access'], $this->unusual());
        $this->getJson('/api/me/logins')->assertOk()->assertJsonCount(0, 'data');

        for ($try = 1; $try <= 10; $try++) {
            $this->login($eve, $this->phone('d', ['CF-Connecting-IP' => "10.0.0.$try"]), 'wrong');
            $this->travel(2)->minutes();
        }
        $this->getJson('/api/me/logins')->assertJsonCount(11, 'data')
            ->assertJsonPath('data.0.type', 'password_guessing')->assertJsonPath('data.0.unusual', true)
            ->assertJsonPath('data.1.type', 'login_failed')->assertJsonPath('data.1.unusual', false);

        $this->app['auth']->forgetGuards();
        $this->withToken('')->getJson('/api/me/logins')->assertUnauthorized();
    }

    public function test_a_blocked_phone_is_logged_out_and_kept_out(): void
    {
        $eve = User::factory()->create();
        $token = $this->login($eve, $this->phone('e'))->json('token');
        $moderator = User::factory()->moderator()->create();
        Sanctum::actingAs($moderator);
        $id = $this->postJson('/api/admin/blocks', ['type' => 'device', 'value' => str_repeat('e', 64)], $this->phone('0', ['CF-Connecting-IP' => '1.1.1.1']))
            ->assertCreated()->assertJsonPath('label', 'Samsung SM-A546E, Android 14')->json('id');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/me', $this->phone('e'))->assertUnauthorized();
        $this->assertSame(0, $eve->tokens()->count());
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->login($eve, $this->phone('e'))->assertForbidden();
        $this->postJson('/api/auth/register', $this->signUp(), $this->phone('e'))->assertForbidden();
        $this->login($eve, $this->phone('f'))->assertOk();
        $this->assertContains('blocked', $this->unusual());

        Sanctum::actingAs($moderator);
        $this->getJson('/api/admin/blocks')->assertJsonCount(1, 'data')->assertJsonPath('data.0.created_by', $moderator->name);
        $this->deleteJson("/api/admin/blocks/$id")->assertNoContent();
        $this->app['auth']->forgetGuards();
        $this->login($eve, $this->phone('e'))->assertOk();
    }

    public function test_a_blocked_address_ends_after_the_chosen_days(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->postJson('/api/admin/blocks', ['type' => 'ip', 'value' => '112.198.1.1', 'days' => 1])->assertCreated();
        $this->app['auth']->forgetGuards();

        $this->open($user, $this->phone())->assertForbidden();
        $this->assertSame(1, $user->tokens()->count());
        $this->travel(25)->hours();
        $this->open($user, $this->phone())->assertOk();
    }

    public function test_staff_cannot_lock_themselves_out(): void
    {
        $admin = User::factory()->admin()->create();
        $this->login($admin, $this->phone('a', ['CF-Connecting-IP' => '5.5.5.5']))->assertOk();
        Sanctum::actingAs(User::factory()->moderator()->create());
        $mine = $this->phone('b', ['CF-Connecting-IP' => '6.6.6.6']);

        foreach ([['ip', '5.5.5.5'], ['ip', '6.6.6.6'], ['device', str_repeat('a', 64)], ['device', str_repeat('b', 64)], ['ip', 'x'], ['device', '%'], ['mac', 'x']] as [$type, $value]) {
            $this->postJson('/api/admin/blocks', ['type' => $type, 'value' => $value], $mine)->assertUnprocessable();
        }
        $this->assertSame(0, Block::count());

        // Even when an address becomes blocked some other way.
        Block::create(['type' => 'ip', 'value' => '6.6.6.6']);
        $this->getJson('/api/admin/blocks', $mine)->assertOk();
    }

    public function test_made_up_phone_details_do_no_harm(): void
    {
        $user = User::factory()->create();
        $this->open($user, $this->phone('a', [
            'X-Device-Id' => "' OR 1=1 --", 'X-Device-Name' => '<script>', 'X-Premium-Uses' => '-99999999999999999999',
        ]))->assertOk();
        $this->assertSame(0, Device::count());
        $this->open($user, $this->phone('a', [
            'X-Device-Name' => str_repeat("\u{1F600}x", 500), 'X-App-Version' => str_repeat('9', 500), 'X-Premium-Uses' => '99999999999999999999',
            'CF-Connecting-IP' => 'not an address',
        ]))->assertOk();
        $this->assertSame(160, strlen(Device::sole()->name));
    }

    public function test_old_activity_is_deleted(): void
    {
        $this->login(User::factory()->create(), $this->phone())->assertOk();
        $this->travel(179)->days();
        $this->artisan('model:prune')->assertSuccessful();
        $this->assertSame([1, 1], [Activity::count(), Device::count()]);
        $this->travel(2)->days();
        $this->artisan('model:prune')->assertSuccessful();
        $this->assertSame([0, 0], [Activity::count(), Device::count()]);
        $this->assertSame(1, User::count());
    }
}
