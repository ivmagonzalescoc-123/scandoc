<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Banner;
use App\Models\Block;
use App\Models\Discount;
use App\Models\Memo;
use App\Models\Release;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    private const INJECTIONS = ["' OR '1'='1", "'; DROP TABLE users; --", '%', "x' UNION SELECT password FROM users --", '\\'];

    private function staff(UserRole $role = UserRole::Admin): User
    {
        return tap(User::factory()->create(['name' => 'Boss']), fn (User $user) => $user->forceFill(['role' => $role])->save());
    }

    public function test_sql_in_the_input_is_only_text(): void
    {
        $ana = User::factory()->create(['name' => 'Ana', 'password' => 'secret-pass']);
        Voucher::factory()->create();
        Sanctum::actingAs($this->staff());

        foreach (self::INJECTIONS as $text) {
            $this->getJson('/api/admin/users?'.http_build_query(['search' => $text]))->assertOk()->assertJsonCount(0, 'data');
            $this->getJson('/api/admin/users?'.http_build_query(['filter' => $text]))->assertUnprocessable();
            $this->postJson('/api/voucher', ['code' => $text])->assertUnprocessable();
            $this->postJson('/api/auth/login', ['email' => $ana->email, 'password' => $text, 'device_name' => 'x'])
                ->assertUnprocessable();
            $this->patchJson("/api/admin/users/{$ana->id}", ['name' => $text])->assertOk()->assertJsonPath('name', $text);
            $ana->update(['name' => 'Ana']);
        }
        $this->getJson('/api/admin/users?search[]=a')->assertUnprocessable();
        $this->assertSame(2, User::count());
    }

    public function test_nobody_can_give_themselves_more_than_their_name(): void
    {
        $extra = ['role' => 'admin', 'plan_period' => 'permanent', 'plan_expires_at' => '2999-01-01', 'id' => 99, 'disabled_at' => null];
        $token = $this->postJson('/api/auth/register', $this->signUp($extra))->assertCreated()->assertJsonPath('user.role', 'user')->assertJsonPath('user.membership.plan', 'free')->json('token');

        $this->withToken($token)->patchJson('/api/me', ['name' => 'Eve 2', 'email' => 'boss@example.com', ...$extra])
            ->assertOk()->assertJsonPath('role', 'user')->assertJsonPath('membership.plan', 'free')->assertJsonPath('email', 'ana@example.com');
    }

    public function test_users_are_kept_out_of_every_staff_address(): void
    {
        $other = User::factory()->create();
        Sanctum::actingAs(User::factory()->create());
        $checked = 0;

        foreach (app('router')->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/admin')) {
                continue;
            }
            $uri = strtr($route->uri(), [
                '{user}' => $other->id,
                '{voucher}' => Voucher::factory()->create()->id,
                '{activity}' => 1,
                '{block}' => Block::firstOrCreate(['type' => 'ip', 'value' => '9.9.9.9'])->id,
                '{discount}' => Discount::value('id'),
                '{memo}' => Memo::firstOrCreate(['title' => 'x', 'body' => 'x'])->id,
                '{banner}' => Banner::firstOrCreate(['image' => 'x', 'width' => 1, 'height' => 1])->id,
                '{release}' => Release::firstOrCreate(['version' => '1.0.0', 'link' => 'https://example.com'])->id,
            ]);
            $this->json($route->methods()[0], $uri)->assertForbidden();
            $checked++;
        }
        $this->assertGreaterThan(10, $checked);
    }

    public function test_made_up_and_unused_tokens_are_refused(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('phone');
        [$id, $secret] = explode('|', $token->plainTextToken);

        foreach (["$id|".strrev($secret), $secret.'x', "$id|", $id] as $fake) {
            $this->withToken($fake)->getJson('/api/me')->assertUnauthorized();
        }

        $token->accessToken->forceFill(['last_used_at' => now()->subDays(179)])->save();
        $this->withToken($token->plainTextToken)->getJson('/api/me')->assertOk();
        $this->app['auth']->forgetGuards();
        $token->accessToken->forceFill(['last_used_at' => now()->subDays(181)])->save();
        $this->withToken($token->plainTextToken)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_staff_sessions_end_sooner(): void
    {
        $token = $this->staff(UserRole::Moderator)->createToken('phone');
        $token->accessToken->forceFill(['created_at' => now()->subDays(15)])->save();
        $this->withToken($token->plainTextToken)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_staff_need_longer_passwords(): void
    {
        Sanctum::actingAs($this->staff());
        $account = ['name' => 'Mo', 'email' => 'mo@example.com', 'password' => 'elevenchars'];
        $this->postJson('/api/admin/users', [...$account, 'role' => 'moderator'])->assertJsonValidationErrors('password');
        $this->postJson('/api/admin/users', [...$account, 'role' => 'user'])->assertCreated();
        $this->putJson('/api/me/password', ['current_password' => 'password', 'password' => 'elevenchars'])
            ->assertJsonValidationErrors('password');
    }

    public function test_production_refuses_leaked_passwords_without_sending_them(): void
    {
        $hash = strtoupper(sha1('password123'));
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(substr($hash, 5).':999')]);
        $this->app['env'] = 'production';

        $this->postJson('/api/auth/register', $this->signUp(['password' => 'password123']))->assertJsonValidationErrors('password');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/'.substr($hash, 0, 5)) && $request->body() === '');
    }

    public function test_sign_ups_and_requests_are_limited(): void
    {
        for ($i = 1; $i <= 11; $i++) {
            $response = $this->postJson('/api/auth/register', []);
        }
        $response->assertTooManyRequests();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/me')->assertOk()->assertHeader('X-RateLimit-Limit', '120');
    }

    public function test_staff_changes_are_logged_without_secrets(): void
    {
        $boss = $this->staff();
        $ana = User::factory()->create();
        Log::spy();
        Sanctum::actingAs($boss);
        $password = $this->postJson("/api/admin/users/{$ana->id}/password")->assertOk()->json('password');
        $this->getJson('/api/admin/users')->assertOk();

        Log::shouldHaveReceived('notice')->once()->withArgs(fn (string $message, array $context) => $context['staff_id'] === $boss->id
            && $context['action'] === "POST api/admin/users/{$ana->id}/password"
            && $context['status'] === 200
            && ! str_contains(json_encode($context), $password));
    }

    public function test_answers_are_not_stored_or_shown_in_browsers(): void
    {
        foreach (['/api/me', '/api/none', '/'] as $uri) {
            $this->getJson("https://localhost$uri", ['Origin' => 'https://evil.example'])
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('Strict-Transport-Security')
                ->assertHeaderMissing('Access-Control-Allow-Origin');
        }
        $this->assertStringContainsString('no-store', $this->getJson('/api/me')->headers->get('Cache-Control'));
    }

    public function test_a_disabled_account_is_out_at_once(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('phone')->plainTextToken;
        $user->forceFill(['disabled_at' => now()])->save();
        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
    }
}
