<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_changes_with_the_current_one_and_logs_out_other_devices(): void
    {
        $user = User::factory()->create(['password' => 'old-secret']);
        $user->createToken('other phone');
        $token = $user->createToken('this phone')->plainTextToken;

        $this->withToken($token)
            ->putJson('/api/me/password', ['current_password' => 'old-secret', 'password' => 'new-secret'])
            ->assertNoContent();

        $this->assertTrue(Hash::check('new-secret', $user->fresh()->password));
        $this->assertSame(['this phone'], $user->tokens()->pluck('name')->all());
    }

    public function test_password_stays_when_the_current_one_is_wrong_or_the_new_one_is_not_allowed(): void
    {
        $user = User::factory()->create(['password' => 'old-secret']);
        $user->createToken('other phone');
        $this->withToken($user->createToken('this phone')->plainTextToken);

        $this->putJson('/api/me/password', ['current_password' => 'guess', 'password' => 'new-secret'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->putJson('/api/me/password', ['current_password' => 'old-secret', 'password' => 'short'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->putJson('/api/me/password', ['current_password' => 'old-secret', 'password' => 'old-secret'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->assertTrue(Hash::check('old-secret', $user->fresh()->password));
        $this->assertSame(2, $user->tokens()->count());
    }

    public function test_guessing_the_current_password_is_limited(): void
    {
        Sanctum::actingAs(User::factory()->create());

        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $response = $this->putJson('/api/me/password', ['current_password' => 'guess', 'password' => 'new-secret']);
        }

        $response->assertTooManyRequests();
    }

    public function test_photo_can_be_added_replaced_and_removed(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/me/avatar')->assertNotFound();

        $first = $this->post('/api/me/avatar', ['photo' => UploadedFile::fake()->image('a.jpg', 256, 256)])
            ->assertOk()->json('avatar_version');
        $photo = UploadedFile::fake()->image('b.jpg', 200, 200);
        $second = $this->post('/api/me/avatar', ['photo' => $photo])->assertOk()->json('avatar_version');

        $this->assertNotNull($first);
        $this->assertNotSame($first, $second);
        $this->assertDatabaseCount('user_avatars', 1);
        $response = $this->get('/api/me/avatar')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame($photo->getContent(), $response->getContent());

        $this->deleteJson('/api/me/avatar')->assertOk()->assertJsonPath('avatar_version', null);
        $this->getJson('/api/me/avatar')->assertNotFound();
    }

    public function test_photo_must_be_a_small_jpeg(): void
    {
        Sanctum::actingAs(User::factory()->create());

        foreach ([
            UploadedFile::fake()->create('page.jpg', 10, 'text/html'),
            UploadedFile::fake()->image('photo.png', 100, 100),
            UploadedFile::fake()->image('huge.jpg', 1100, 100),
            UploadedFile::fake()->image('heavy.jpg', 100, 100)->size(61),
        ] as $photo) {
            $this->post('/api/me/avatar', ['photo' => $photo], ['Accept' => 'application/json'])
                ->assertUnprocessable()->assertJsonValidationErrors('photo');
        }
    }

    public function test_photos_are_private_to_their_owner(): void
    {
        $this->getJson('/api/me/avatar')->assertUnauthorized();
        $this->postJson('/api/me/avatar')->assertUnauthorized();
    }
}
