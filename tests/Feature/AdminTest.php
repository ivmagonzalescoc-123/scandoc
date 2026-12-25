<?php

namespace Tests\Feature;

use App\Enums\PlanPeriod;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_regular_users_cannot_open_the_admin_area(): void
    {
        $other = User::factory()->create();
        Sanctum::actingAs(User::factory()->create());

        foreach (['overview', 'users', "users/{$other->id}", 'subscriptions', 'vouchers', 'revenue'] as $path) {
            $this->getJson("/api/admin/{$path}")->assertForbidden();
        }
        $this->postJson('/api/admin/vouchers', ['period' => 'permanent', 'max_uses' => 1])->assertForbidden();
        $this->patchJson("/api/admin/users/{$other->id}/membership", ['plan' => 'permanent'])->assertForbidden();
        $this->patchJson("/api/admin/users/{$other->id}", ['name' => 'Hacked'])->assertForbidden();
        $this->postJson("/api/admin/users/{$other->id}/password")->assertForbidden();
    }

    public function test_moderators_cannot_see_revenue_or_manage_staff(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();
        $user->grantPremium(PlanPeriod::Monthly, 'purchase', amountCents: 499);
        $moderator = User::factory()->moderator()->create();
        Sanctum::actingAs($moderator);

        $this->getJson('/api/admin/revenue')->assertForbidden();
        $this->getJson('/api/admin/overview')->assertOk()->assertJsonMissingPath('total_cents');
        $this->getJson('/api/admin/subscriptions')->assertOk()
            ->assertJsonPath('data.0.source', 'purchase')
            ->assertJsonMissingPath('data.0.amount_cents');
        $this->getJson("/api/admin/users/{$user->id}")->assertOk()->assertJsonMissingPath('events.0.amount_cents');

        $this->patchJson("/api/admin/users/{$user->id}/role", ['role' => 'admin'])->assertForbidden();
        $this->postJson('/api/admin/users', [])->assertForbidden();
        foreach ([$admin, $moderator, User::factory()->moderator()->create()] as $staff) {
            $this->patchJson("/api/admin/users/{$staff->id}", ['name' => 'Hacked'])->assertForbidden();
            $this->postJson("/api/admin/users/{$staff->id}/password")->assertForbidden();
            $this->patchJson("/api/admin/users/{$staff->id}/status", ['disabled' => true])->assertForbidden();
            $this->patchJson("/api/admin/users/{$staff->id}/membership", ['plan' => 'monthly'])->assertForbidden();
        }
    }

    public function test_admins_see_what_customers_paid(): void
    {
        $user = User::factory()->create();
        $user->grantPremium(PlanPeriod::Monthly, 'purchase', amountCents: 499);
        $user->grantPremium(PlanPeriod::Yearly, 'staff');
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson('/api/admin/revenue')->assertOk()
            ->assertJsonPath('total_cents', 499)
            ->assertJsonPath('purchases', 1)
            ->assertJsonPath('months.0.amount_cents', 499)
            ->assertJsonPath('months.1.amount_cents', 0);
        $this->getJson('/api/admin/subscriptions')->assertJsonPath('data.1.amount_cents', 499);
    }

    public function test_disabling_signs_the_user_out_until_enabled_again(): void
    {
        $user = User::factory()->create(['password' => 'secret-pass']);
        $user->createToken('phone');
        $credentials = ['email' => $user->email, 'password' => 'secret-pass', 'device_name' => 'Pixel'];
        Sanctum::actingAs(User::factory()->moderator()->create());

        $this->patchJson("/api/admin/users/{$user->id}/status", ['disabled' => true])
            ->assertOk()->assertJsonPath('disabled', true);
        $this->assertSame(0, $user->tokens()->count());
        $this->postJson('/api/auth/login', $credentials)
            ->assertUnprocessable()->assertJsonPath('errors.email.0', 'This account has been disabled.');

        $this->patchJson("/api/admin/users/{$user->id}/status", ['disabled' => false])->assertOk();
        $this->postJson('/api/auth/login', $credentials)->assertOk();
    }

    public function test_staff_change_a_name_but_not_the_email(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.com']);
        Sanctum::actingAs(User::factory()->moderator()->create());

        $this->patchJson("/api/admin/users/{$user->id}", ['name' => 'Ana Cruz', 'email' => 'new@example.com', 'role' => 'admin'])
            ->assertOk()->assertJsonPath('name', 'Ana Cruz')->assertJsonPath('email', 'ana@example.com')->assertJsonPath('role', 'user');
        $this->assertSame('ana@example.com', $user->fresh()->email);
        $this->patchJson("/api/admin/users/{$user->id}", ['name' => ''])->assertUnprocessable();
    }

    public function test_staff_give_a_user_a_random_password(): void
    {
        $user = User::factory()->create(['password' => 'forgotten-pass']);
        $user->createToken('phone');
        Sanctum::actingAs(User::factory()->moderator()->create());
        $reset = fn (): string => $this->postJson("/api/admin/users/{$user->id}/password")->assertOk()->json('password');
        $login = fn (string $password) => $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => $password, 'device_name' => 'x']);

        $first = $reset();
        $this->assertSame(0, $user->tokens()->count());
        $second = $reset();

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{12}$/', $second);
        $this->assertNotSame($first, $second);
        $login('forgotten-pass')->assertUnprocessable();
        $login($second)->assertOk();
    }

    public function test_a_token_of_a_disabled_account_is_refused(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['disabled_at' => now()])->save();

        $this->withToken($user->createToken('phone')->plainTextToken)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_staff_upgrade_extend_and_downgrade_premium(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create();
        Sanctum::actingAs(User::factory()->moderator()->create());
        $change = fn (string $plan) => $this->patchJson("/api/admin/users/{$user->id}/membership", ['plan' => $plan])->assertOk();

        $change('weekly');
        $change('monthly');
        $this->assertTrue($user->fresh()->plan_expires_at->equalTo(now()->addWeek()->addMonth()));

        $change('permanent')->assertJsonPath('membership.period', 'permanent')
            ->assertJsonPath('membership.plan', 'premium')->assertJsonPath('membership.expires_at', null);
        $change('monthly');
        $this->assertTrue($user->fresh()->plan_expires_at->equalTo(now()->addMonth()));

        $change('free')->assertJsonPath('membership.plan', 'free');
        $this->assertSame(5, $user->subscriptionEvents()->count());
    }

    public function test_admins_add_staff_but_cannot_change_themselves(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();
        Sanctum::actingAs($admin);

        $this->patchJson("/api/admin/users/{$user->id}/role", ['role' => 'moderator'])->assertOk()->assertJsonPath('role', 'moderator');
        $this->postJson('/api/admin/users', [
            'name' => 'Second', 'email' => 'second@example.com', 'password' => 'secret-pass-12', 'role' => 'admin',
        ])->assertCreated()->assertJsonPath('role', 'admin');

        $this->patchJson("/api/admin/users/{$admin->id}/role", ['role' => 'user'])->assertForbidden();
        $this->patchJson("/api/admin/users/{$admin->id}/status", ['disabled' => true])->assertForbidden();
    }

    public function test_nobody_can_choose_their_own_role(): void
    {
        $this->postJson('/api/auth/register', $this->signUp(['role' => 'admin']))->assertCreated()->assertJsonPath('user.role', 'user');

        Sanctum::actingAs($user = User::where('email', 'ana@example.com')->sole());
        $this->patchJson('/api/me', ['name' => 'Eve', 'role' => 'admin'])->assertOk();
        $this->assertSame(UserRole::User, $user->fresh()->role);
    }

    public function test_users_can_be_searched_and_filtered(): void
    {
        $permanent = User::factory()->create(['name' => 'Ana Cruz']);
        $permanent->grantPremium(PlanPeriod::Permanent, 'staff');
        $weekly = User::factory()->create(['name' => 'Ben']);
        $weekly->grantPremium(PlanPeriod::Weekly, 'staff');
        $expired = User::factory()->create(['name' => 'Cal']);
        $expired->forceFill(['plan_period' => 'monthly', 'plan_expires_at' => now()->subDay()])->save();
        $admin = User::factory()->admin()->create(['name' => 'Boss']);
        Sanctum::actingAs($admin);
        $ids = fn (string $query) => array_column($this->getJson("/api/admin/users?{$query}")->assertOk()->json('data'), 'id');

        $this->assertSame([$permanent->id], $ids('search=ana%20cr'));
        $this->assertSame([], $ids('search=%25'));
        $this->assertSame([$weekly->id, $permanent->id], $ids('filter=premium'));
        $this->assertSame([$admin->id, $expired->id], $ids('filter=free'));
        $this->assertSame([$admin->id], $ids('filter=staff'));
    }

    public function test_members_and_staff_are_listed_apart_and_sorted_by_when_they_were_last_seen(): void
    {
        $early = User::factory()->create(['email' => 'early@example.com', 'password' => 'secret-pass']);
        $late = User::factory()->create();
        $never = User::factory()->create();
        $moderator = User::factory()->moderator()->create();
        $late->forceFill(['last_seen_at' => now()->subDay()])->save();
        Sanctum::actingAs($moderator);
        $ids = fn (string $query) => array_column($this->getJson("/api/admin/users?{$query}")->assertOk()->json('data'), 'id');

        $this->assertSame([$never->id, $late->id, $early->id], $ids('group=members&sort=registered'));
        $this->assertSame([$moderator->id], $ids('group=staff'));

        $this->postJson('/api/auth/login', ['email' => 'early@example.com', 'password' => 'secret-pass', 'device_name' => 'x'])->assertOk();
        $this->assertSame([$early->id, $late->id, $never->id], $ids('group=members&sort=last_seen'));
        $this->getJson('/api/admin/users?group=members&sort=last_seen')->assertJsonPath('data.2.last_seen_at', null)
            ->assertJsonPath('data.0.last_seen_at', $early->fresh()->last_seen_at->toIso8601String());
    }

    public function test_opening_the_app_counts_as_seen(): void
    {
        Sanctum::actingAs($user = User::factory()->create());
        $this->getJson('/api/me')->assertOk();
        $this->assertTrue($user->fresh()->last_seen_at->isAfter(now()->subMinute()));

        // Not written again within five minutes.
        $seen = $user->fresh()->last_seen_at;
        $this->travel(2)->minutes();
        $this->getJson('/api/me')->assertOk();
        $this->assertTrue($user->fresh()->last_seen_at->equalTo($seen));
    }

    public function test_nobody_can_change_the_main_admin(): void
    {
        $oldest = User::factory()->admin()->create();
        $main = User::factory()->admin()->create(['email' => 'owner@example.com']);
        $other = User::factory()->admin()->create();
        $refused = function (User $as, User $target): void {
            Sanctum::actingAs($as);
            $url = "/api/admin/users/{$target->id}";
            $this->getJson($url)->assertOk()->assertJsonPath('user.main_admin', true)->assertJsonPath('user.can_manage', false);
            $this->patchJson($url, ['name' => 'Hacked'])->assertForbidden();
            $this->postJson("{$url}/password")->assertForbidden();
            $this->patchJson("{$url}/status", ['disabled' => true])->assertForbidden();
            $this->patchJson("{$url}/membership", ['plan' => 'free'])->assertForbidden();
            $this->patchJson("{$url}/role", ['role' => 'user'])->assertForbidden();
            $this->postJson('/api/admin/vouchers', ['period' => 'weekly', 'user_ids' => [$target->id]])->assertForbidden();
        };

        // The one with ADMIN_EMAIL, or else the oldest admin.
        config(['membership.first_admin.email' => ' Owner@example.com ']);
        $refused($other, $main);
        $refused($oldest, $main);
        config(['membership.first_admin.email' => null]);
        $refused($other, $oldest);

        // The main admin still manages the others.
        Sanctum::actingAs($oldest);
        $this->patchJson("/api/admin/users/{$other->id}/role", ['role' => 'moderator'])->assertOk()->assertJsonPath('main_admin', false);
    }

    public function test_first_admin_replaces_the_password_of_whoever_took_the_email(): void
    {
        $user = User::factory()->create(['email' => 'boss@example.com', 'password' => 'taken-by-someone']);
        $user->createToken('phone');
        config(['membership.first_admin' => ['email' => 'Boss@example.com', 'password' => 'a-long-password']]);

        $this->artisan('app:create-first-admin')->assertSuccessful();

        $this->assertTrue($user->fresh()->isAdmin());
        $this->assertSame(0, $user->tokens()->count());
        $this->postJson('/api/auth/login', ['email' => 'boss@example.com', 'password' => 'a-long-password', 'device_name' => 'x'])->assertOk();

        config(['membership.first_admin.email' => 'other@example.com']);
        $this->artisan('app:create-first-admin')->assertSuccessful();
        $this->assertSame(1, User::count());
    }
}
