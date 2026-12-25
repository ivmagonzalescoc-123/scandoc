<?php

namespace Tests\Feature;

use App\Mail\PasswordResetCode;
use App\Models\PasswordReset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google' => ['client_id' => 'id', 'client_secret' => 'secret', 'refresh_token' => 'refresh']]);
    }

    /**
     * @return array{0: string, 1: string} The token for the phone and the emailed code.
     */
    private function requestCode(string $email = 'ana@example.com'): array
    {
        $token = $this->postJson('/api/auth/password/forgot', ['email' => $email])->assertStatus(202)->json('reset');

        return [$token, Mail::sent(PasswordResetCode::class)->last()->code];
    }

    private function reset(string $token, string $code, string $password = 'brand-new-pass'): TestResponse
    {
        return $this->postJson('/api/auth/password/reset', [
            'reset' => $token, 'code' => $code, 'password' => $password, 'device_name' => 'Pixel',
        ]);
    }

    private function login(string $password): TestResponse
    {
        return $this->postJson('/api/auth/login', ['email' => 'ana@example.com', 'password' => $password, 'device_name' => 'x']);
    }

    private function wrong(string $code): string
    {
        return $code === '000000' ? '000001' : '000000';
    }

    public function test_the_emailed_code_sets_a_new_password_and_logs_out_other_devices(): void
    {
        Mail::fake();
        $user = User::factory()->unverified()->create(['email' => 'ana@example.com', 'password' => 'forgotten-pass']);
        $user->createToken('lost phone');
        [$token, $code] = $this->requestCode('Ana@Example.com');
        Mail::assertSent(PasswordResetCode::class, fn ($mail) => $mail->hasTo('ana@example.com'));
        $this->assertDatabaseMissing('password_resets', ['code' => $code]);
        $this->assertDatabaseMissing('password_resets', ['token' => $token]);
        $this->login('forgotten-pass')->assertOk();

        $session = $this->reset($token, $code)->assertOk()->assertJsonPath('user.id', $user->id)->json('token');
        $this->assertSame(['Pixel'], $user->tokens()->pluck('name')->all());
        $this->withToken($session)->getJson('/api/me')->assertOk();
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->login('forgotten-pass')->assertUnprocessable();
        $this->login('brand-new-pass')->assertOk();

        // A code works once.
        $this->reset($token, $code, 'another-pass')->assertJsonValidationErrors(['code' => 'no longer works']);
    }

    public function test_a_code_stops_working_after_five_tries_or_ten_minutes(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'ana@example.com', 'password' => 'forgotten-pass']);
        [$token, $code] = $this->requestCode();

        for ($try = 1; $try <= 5; $try++) {
            $this->reset($token, $this->wrong($code))->assertJsonValidationErrors(['code' => 'isn’t right']);
        }
        $this->reset($token, $code)->assertJsonValidationErrors(['code' => 'no longer works']);

        [$token, $code] = $this->requestCode();
        $this->travel(11)->minutes();
        $this->reset($token, $code)->assertJsonValidationErrors(['code' => 'no longer works']);
        $this->login('forgotten-pass')->assertOk();
    }

    public function test_a_code_only_works_on_the_phone_that_asked(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'ana@example.com']);
        User::factory()->create(['email' => 'eve@example.com']);
        [, $code] = $this->requestCode();
        [$other, $otherCode] = $this->requestCode('eve@example.com');

        if ($code !== $otherCode) {
            $this->reset($other, $code)->assertJsonValidationErrors('code');
        }
        $this->reset('made-up', $code)->assertJsonValidationErrors('code');
    }

    public function test_an_email_without_an_account_gets_the_same_answers_but_no_email(): void
    {
        Mail::fake();
        $token = $this->postJson('/api/auth/password/forgot', ['email' => 'nobody@example.com'])
            ->assertStatus(202)->assertJsonPath('email', 'nobody@example.com')->json('reset');
        Mail::assertNothingSent();
        $this->reset($token, '123456')->assertJsonValidationErrors('code');
        $this->assertSame(0, User::count());
    }

    public function test_a_password_that_is_refused_does_not_use_up_the_code(): void
    {
        Mail::fake();
        User::factory()->moderator()->create(['email' => 'ana@example.com']);
        [$token, $code] = $this->requestCode();
        $this->reset($token, $code, 'short')->assertJsonValidationErrors('password');
        $this->reset($token, $code, 'eleven-char')->assertJsonValidationErrors(['password' => '12 characters']);
        $this->reset($token, $code, 'twelve-chars')->assertOk();
    }

    public function test_a_disabled_account_stays_closed(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'ana@example.com']);
        $user->forceFill(['disabled_at' => now()])->save();
        [$token, $code] = $this->requestCode();
        $this->reset($token, $code)->assertJsonValidationErrors(['code' => 'disabled']);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_codes_to_one_email_are_limited_per_hour_and_per_day(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'ana@example.com']);

        foreach ([1, 2] as $hour) {
            for ($i = 1; $i <= 5; $i++) {
                $this->requestCode();
            }
            $this->postJson('/api/auth/password/forgot', ['email' => 'ana@example.com'])->assertTooManyRequests();
            $this->travel(61)->minutes();
        }
        $this->postJson('/api/auth/password/forgot', ['email' => 'ana@example.com'])
            ->assertTooManyRequests()->assertJsonPath('message', 'Too many codes were sent to this email. Try again tomorrow.');
        $this->travel(23)->hours();
        $this->requestCode();
        Mail::assertSentCount(11);
        $this->assertSame(1, PasswordReset::count());
    }

    public function test_the_email_says_what_the_code_is_for(): void
    {
        $mail = new PasswordResetCode('Ana', '123456');
        $mail->assertSeeInHtml('123456')->assertSeeInHtml('choose a new password')->assertDontSeeInHtml('signing up');
        $mail->assertSeeInText('123456')->assertSeeInText('Your password stays the same.');
    }

    public function test_a_failed_or_missing_gmail_is_reported(): void
    {
        User::factory()->create(['email' => 'ana@example.com']);
        Http::fake(['*' => Http::response(['error' => 'invalid_grant'], 400)]);
        $this->postJson('/api/auth/password/forgot', ['email' => 'ana@example.com'])->assertServiceUnavailable();
        $this->assertSame(0, PasswordReset::count());

        config(['services.google.refresh_token' => null]);
        $this->postJson('/api/auth/password/forgot', ['email' => 'ana@example.com'])->assertServiceUnavailable();
    }
}
