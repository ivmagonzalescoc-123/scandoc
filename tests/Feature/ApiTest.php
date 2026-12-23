<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_returns_token_and_free_membership(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Ana Cruz',
            'email' => 'ana@example.com',
            'password' => 'secret-pass',
            'device_name' => 'iPhone',
        ]);

        $response->assertCreated()
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email', 'membership']])
            ->assertJsonPath('user.membership.plan', 'free');
    }

    public function test_register_rejects_duplicate_email_and_short_password(): void
    {
        User::factory()->create(['email' => 'ana@example.com']);

        $this->postJson('/api/auth/register', [
            'name' => 'Ana',
            'email' => 'ana@example.com',
            'password' => 'short',
            'device_name' => 'iPhone',
        ])->assertUnprocessable()->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_login_with_correct_and_wrong_password(): void
    {
        User::factory()->create(['email' => 'ana@example.com', 'password' => 'secret-pass']);

        $this->postJson('/api/auth/login', [
            'email' => 'ana@example.com',
            'password' => 'wrong-pass',
            'device_name' => 'Pixel',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->postJson('/api/auth/login', [
            'email' => 'ANA@example.com',
            'password' => 'secret-pass',
            'device_name' => 'Pixel',
        ])->assertOk()->assertJsonStructure(['token', 'user']);
    }

    public function test_me_requires_a_token(): void
    {
        $this->getJson('/api/me')->assertUnauthorized();
    }

    public function test_subscribe_extends_premium_and_cancel_ends_it(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/subscription', ['period' => 'monthly'])
            ->assertOk()
            ->assertJsonPath('membership.plan', 'premium')
            ->assertJsonPath('membership.period', 'monthly');

        $this->getJson('/api/me')->assertJsonPath('membership.plan', 'premium');

        $this->deleteJson('/api/subscription')->assertOk()->assertJsonPath('membership.plan', 'free');
    }

    public function test_premium_is_never_granted_without_payment_in_production(): void
    {
        $this->app['env'] = 'production';
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/subscription', ['period' => 'yearly'])
            ->assertServiceUnavailable()
            ->assertJsonPath('message', 'Premium can’t be purchased yet. Please try again later.');

        $this->assertFalse($user->fresh()->isPremium());
    }

    public function test_expired_premium_reads_as_free(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['plan_period' => 'monthly', 'plan_expires_at' => now()->subDay()])->save();
        Sanctum::actingAs($user);

        $this->getJson('/api/me')->assertJsonPath('membership.plan', 'free');
    }

    public function test_update_name(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->patchJson('/api/me', ['name' => 'New Name'])->assertOk()->assertJsonPath('name', 'New Name');
    }

    public function test_logout_revokes_the_token(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('phone')->plainTextToken;

        $this->withToken($token)->postJson('/api/auth/logout')->assertNoContent();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_password_guessing_is_limited_even_from_changing_addresses(): void
    {
        for ($attempt = 1; $attempt <= 11; $attempt++) {
            $response = $this->postJson('/api/auth/login', [
                'email' => 'ana@example.com', 'password' => 'guess', 'device_name' => 'x',
            ], ['CF-Connecting-IP' => "10.0.0.{$attempt}"]);
        }

        $response->assertTooManyRequests();
    }
}
