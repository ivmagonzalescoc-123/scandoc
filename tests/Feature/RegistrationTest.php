<?php

namespace Tests\Feature;

use App\Mail\VerificationCode;
use App\Models\PendingRegistration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private function connectGmail(): void
    {
        config(['services.google' => ['client_id' => 'id', 'client_secret' => 'secret', 'refresh_token' => 'refresh']]);
    }

    /**
     * @return array{0: string, 1: string} The sign-up token and the emailed code.
     */
    private function requestCode(array $changes = []): array
    {
        $token = $this->postJson('/api/auth/register', $this->signUp($changes))->assertStatus(202)->json('sign_up');
        $code = Mail::sent(VerificationCode::class)->last()->code;

        return [$token, $code];
    }

    private function verify(string $token, string $code): TestResponse
    {
        return $this->postJson('/api/auth/register/verify', ['sign_up' => $token, 'code' => $code, 'device_name' => 'Pixel']);
    }

    public function test_the_account_is_made_after_the_emailed_code(): void
    {
        $this->connectGmail();
        Mail::fake();
        [$token, $code] = $this->requestCode();
        $this->assertSame(0, User::count());
        $this->assertDatabaseMissing('pending_registrations', ['code' => $code]);
        $this->assertDatabaseMissing('pending_registrations', ['password' => 'secret-pass']);

        $this->verify($token, $code)->assertCreated()
            ->assertJsonPath('user.name', 'Ana Cruz')->assertJsonPath('user.phone', '+639171234567')
            ->assertJsonPath('user.terms_accepted', true)->assertJsonStructure(['token']);
        $this->assertNotNull(User::sole()->email_verified_at);
        $this->assertSame(0, PendingRegistration::count());
        $this->postJson('/api/auth/login', ['email' => 'ana@example.com', 'password' => 'secret-pass', 'device_name' => 'x'])->assertOk();
        $this->verify($token, $code)->assertUnprocessable();
    }

    public function test_a_code_stops_working_after_five_tries_or_ten_minutes(): void
    {
        $this->connectGmail();
        Mail::fake();
        [$token, $code] = $this->requestCode();
        $wrong = $code === '000000' ? '000001' : '000000';

        for ($try = 1; $try <= 5; $try++) {
            $this->verify($token, $wrong)->assertJsonValidationErrors('code');
        }
        $this->verify($token, $code)->assertJsonValidationErrors(['code' => 'no longer works']);

        [$token, $code] = $this->requestCode();
        $this->travel(11)->minutes();
        $this->verify($token, $code)->assertJsonValidationErrors(['code' => 'no longer works']);
        $this->assertSame(0, User::count());
    }

    public function test_nobody_can_put_their_password_on_someone_elses_sign_up(): void
    {
        $this->connectGmail();
        Mail::fake();
        [$owner, $ownCode] = $this->requestCode();
        [, $attackersCode] = $this->requestCode(['password' => 'attackers-pass']);

        // The owner gets both emails, but the attacker's code only fits the attacker's sign-up.
        if ($attackersCode !== $ownCode) {
            $this->verify($owner, $attackersCode)->assertJsonValidationErrors('code');
        }
        $this->verify($owner, $ownCode)->assertCreated();
        $this->postJson('/api/auth/login', ['email' => 'ana@example.com', 'password' => 'attackers-pass', 'device_name' => 'x'])
            ->assertUnprocessable();
    }

    public function test_codes_to_one_email_are_limited(): void
    {
        $this->connectGmail();
        Mail::fake();

        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/auth/register', $this->signUp())->assertStatus(202);
        }
        $this->postJson('/api/auth/register', $this->signUp())->assertTooManyRequests();
        Mail::assertSentCount(5);
    }

    public function test_the_code_goes_out_through_gmail(): void
    {
        $this->connectGmail();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'access']),
            'gmail.googleapis.com/*' => Http::response(['id' => '1']),
        ]);
        $this->postJson('/api/auth/register', $this->signUp())->assertStatus(202);

        Http::assertSent(fn ($request) => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['refresh_token'] === 'refresh' && $request['grant_type'] === 'refresh_token');
        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), 'gmail/v1/users/me/messages/send')) {
                return false;
            }
            $email = base64_decode(strtr($request['raw'], '-_', '+/'));

            return $request->hasHeader('Authorization', 'Bearer access')
                && str_contains($email, 'To: ana@example.com')
                && preg_match('/Subject: \d{6} is your ScanDoc code/', $email) === 1;
        });
    }

    public function test_a_failed_email_is_reported_and_can_be_tried_again(): void
    {
        $this->connectGmail();
        Http::fake(['*' => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->postJson('/api/auth/register', $this->signUp())->assertServiceUnavailable();
        $this->assertSame(0, PendingRegistration::count());
        $this->assertSame(0, User::count());
    }

    public function test_without_gmail_the_account_is_made_at_once_and_marked_unchecked(): void
    {
        $this->postJson('/api/auth/register', $this->signUp())->assertCreated();
        $this->assertNull(User::sole()->email_verified_at);
        $this->assertNotNull(User::sole()->terms_accepted_at);
    }

    public function test_every_detail_but_the_number_and_the_agreement_are_needed(): void
    {
        foreach (['first_name', 'last_name', 'email', 'password', 'terms_version'] as $field) {
            $this->postJson('/api/auth/register', $this->signUp([$field => '']))->assertJsonValidationErrors($field);
        }
        $this->travel(2)->minutes();
        foreach (['12345', '0917 123', '+0917123456789', 'phone', ['0917'], '0917 123 45678', '+63 917 123 456', '+63 2 8123 4567'] as $phone) {
            $this->travel(1)->minutes();
            $this->postJson('/api/auth/register', $this->signUp(['phone' => $phone]))->assertJsonValidationErrors('phone');
        }
        $this->travel(2)->minutes();
        foreach (['Ana1', 'Ana@home', '<b>Ana</b>', '...', str_repeat('a', 101)] as $name) {
            $this->postJson('/api/auth/register', $this->signUp(['first_name' => $name]))->assertJsonValidationErrors('first_name');
        }
        $this->postJson('/api/auth/register', $this->signUp(['terms_version' => 'old']))->assertJsonValidationErrors('terms_version');
        $this->travel(2)->minutes();
        $this->postJson('/api/auth/register', ['name' => 'Old App', 'email' => 'old@example.com', 'password' => 'secret-pass', 'device_name' => 'x'])
            ->assertUnprocessable()->assertJsonPath('message', 'Update ScanDoc to create an account.');
        $this->assertSame(0, User::count());
    }

    public function test_a_number_is_optional_and_belongs_to_one_account(): void
    {
        foreach ([null, '', ' '] as $i => $none) {
            $this->postJson('/api/auth/register', $this->signUp(['phone' => $none, 'email' => "a$i@example.com"]))
                ->assertCreated()->assertJsonPath('user.phone', null);
        }
        $this->postJson('/api/auth/register', $this->signUp())->assertCreated()->assertJsonPath('user.phone', '+639171234567');
        $this->postJson('/api/auth/register', $this->signUp(['phone' => '+63 917 123 4567', 'email' => 'other@example.com']))
            ->assertJsonValidationErrors(['phone' => 'Another account already uses this number.']);
    }

    public function test_a_number_taken_while_the_code_is_on_its_way_is_left_out(): void
    {
        $this->connectGmail();
        Mail::fake();
        $ana = $this->requestCode();
        $without = $this->requestCode(['phone' => null, 'email' => 'none@example.com']);
        User::factory()->create()->forceFill(['phone' => '+639171234567'])->save();

        $this->verify(...$ana)->assertCreated()->assertJsonPath('user.phone', null);
        $this->verify(...$without)->assertCreated()->assertJsonPath('user.phone', null);
    }

    public function test_people_add_change_and_remove_their_number_later(): void
    {
        [$ana, $ben] = User::factory()->count(2)->create();
        $as = fn (User $user) => $this->actingAs($user);
        $as($ana)->putJson('/api/me/phone', ['phone' => '0917 123 4567'])->assertOk()->assertJsonPath('phone', '+639171234567');
        // Saving the same number again is fine for its owner only.
        $as($ana)->putJson('/api/me/phone', ['phone' => '+639171234567'])->assertOk();
        $as($ben)->putJson('/api/me/phone', ['phone' => '0917-123-4567'])
            ->assertJsonValidationErrors(['phone' => 'Another account already uses this number.']);
        $as($ben)->putJson('/api/me/phone', ['phone' => '0917 123'])->assertJsonValidationErrors('phone');
        $this->assertNull($ben->fresh()->phone);

        $as($ana)->putJson('/api/me/phone', ['phone' => null])->assertOk()->assertJsonPath('phone', null);
        $as($ben)->putJson('/api/me/phone', ['phone' => '0917 123 4567'])->assertOk()->assertJsonPath('phone', '+639171234567');
    }

    public function test_real_names_and_numbers_from_elsewhere_are_accepted(): void
    {
        foreach ([['María-José', 'O’Neil Jr.', '+65 8123 4567', '+6581234567'], ['Ñoño', "D'Cruz", '639171234567', '+639171234567']] as $i => [$first, $last, $phone, $saved]) {
            $this->postJson('/api/auth/register', $this->signUp(['first_name' => $first, 'last_name' => $last, 'phone' => $phone, 'email' => "a$i@example.com"]))
                ->assertCreated()->assertJsonPath('user.name', "$first $last")->assertJsonPath('user.phone', $saved);
        }
    }

    public function test_accounts_from_before_agree_later(): void
    {
        $user = User::factory()->create(['name' => 'Maria Clara Santos', 'password' => 'secret-pass']);
        $token = $user->createToken('phone')->plainTextToken;
        $this->withToken($token)->getJson('/api/me')->assertJsonPath('terms_accepted', false);
        $this->withToken($token)->postJson('/api/me/terms', ['terms_version' => 'old'])->assertUnprocessable();
        $this->withToken($token)->postJson('/api/me/terms', ['terms_version' => config('membership.terms_version')])
            ->assertJsonPath('terms_accepted', true);

        $this->withToken($token)->patchJson('/api/me', ['name' => 'Maria Clara Reyes'])
            ->assertJsonPath('first_name', 'Maria Clara')->assertJsonPath('last_name', 'Reyes');
        $this->withToken($token)->patchJson('/api/me', ['first_name' => 'Mia', 'last_name' => 'Reyes'])->assertJsonPath('name', 'Mia Reyes');
        $this->withToken($token)->patchJson('/api/me', ['first_name' => 'Mia'])->assertUnprocessable();
    }
}
