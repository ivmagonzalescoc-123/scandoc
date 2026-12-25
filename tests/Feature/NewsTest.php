<?php

namespace Tests\Feature;

use App\Enums\PlanPeriod;
use App\Models\Activity;
use App\Models\Banner;
use App\Models\Discount;
use App\Models\Memo;
use App\Models\Release;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NewsTest extends TestCase
{
    use RefreshDatabase;

    /** A real 2 by 1 pixel JPEG, because the server has no GD to make one. */
    private function picture(string $name = 'promo.jpg'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(
            '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wAALCAABAAIBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAAA//EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AR//Z'
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function discount(array $changes = []): array
    {
        return ['name' => 'New Year', 'percent' => 30, 'period' => null, 'first_time_only' => false, ...$changes];
    }

    public function test_a_first_year_costs_20_percent_less(): void
    {
        $this->getJson('/api/news')->assertOk()
            ->assertJsonPath('prices.monthly.price_cents', 12900)->assertJsonPath('prices.monthly.offer', null)
            ->assertJsonPath('prices.yearly.full_cents', 154800)->assertJsonPath('prices.yearly.price_cents', 123800)
            ->assertJsonPath('prices.yearly.offer', 'First-time subscribers')
            ->assertJsonPath('memos', [])->assertJsonPath('banners', [])->assertJsonPath('release', null);

        $user = User::factory()->create();
        $yearly = fn () => $this->withToken($user->createToken('phone')->plainTextToken)->getJson('/api/news')->json('prices.yearly.price_cents');
        $user->grantPremium(PlanPeriod::Weekly, 'voucher');
        $this->assertSame(123800, $yearly());
        $user->grantPremium(PlanPeriod::Monthly, 'voucher');
        $this->app['auth']->forgetGuards();
        $this->assertSame(154800, $yearly());

        // Staff see the price for that person.
        Sanctum::actingAs(User::factory()->moderator()->create());
        $this->getJson("/api/admin/users/{$user->id}")->assertJsonPath('prices.yearly.price_cents', 154800);
    }

    public function test_the_largest_discount_counts_while_it_runs(): void
    {
        Sanctum::actingAs(User::factory()->moderator()->create());
        $id = $this->postJson('/api/admin/discounts', $this->discount([
            'starts_at' => now()->addDay()->setTimezone('Asia/Manila')->toIso8601String(), 'ends_at' => now()->addDays(3)->toIso8601String(),
        ]))->assertCreated()->assertJsonPath('status', 'planned')->json('id');
        $prices = fn () => $this->getJson('/api/news')->json('prices');
        $this->assertSame([12900, 123800], array_column($prices(), 'price_cents'));

        $this->travel(25)->hours();
        // 129 less 30% is 90.30, shown in whole pesos.
        $this->assertSame([9000, 108400], array_column($prices(), 'price_cents'));
        $this->assertSame('New Year', $prices()['yearly']['offer']);
        $this->patchJson("/api/admin/discounts/$id", ['disabled' => true])->assertJsonPath('status', 'off');
        $this->assertSame(12900, $prices()['monthly']['price_cents']);
        $this->patchJson("/api/admin/discounts/$id", ['disabled' => false])->assertJsonPath('status', 'active');
        $this->travel(3)->days();
        $this->assertSame(12900, $prices()['monthly']['price_cents']);
        $this->getJson('/api/admin/discounts')->assertJsonPath('data.0.status', 'ended')->assertJsonPath('meta.total', 2);

        $this->deleteJson("/api/admin/discounts/$id")->assertNoContent();
        $this->assertSame(1, Discount::count());
    }

    public function test_a_discount_must_make_sense(): void
    {
        Sanctum::actingAs(User::factory()->moderator()->create());
        foreach ([['percent' => 0], ['percent' => 91], ['period' => 'weekly'], ['name' => ''], ['ends_at' => now()->subDay()->toIso8601String()]] as $wrong) {
            $this->postJson('/api/admin/discounts', $this->discount($wrong))->assertJsonValidationErrors(array_key_first($wrong));
        }
    }

    /**
     * @return list<string>
     */
    private function notices(array $headers = []): array
    {
        return array_column($this->getJson('/api/news', $headers)->assertOk()->json('notices'), 'title');
    }

    public function test_people_are_told_about_every_change_to_their_premium(): void
    {
        $this->getJson('/api/news')->assertJsonPath('notices', []);
        $ana = User::factory()->create();
        $staff = User::factory()->moderator()->create();
        $voucher = Voucher::create(['code' => 'AAAABBBBCCCC', 'period' => 'weekly', 'max_uses' => 5]);
        User::factory()->create()->grantPremium(PlanPeriod::Permanent, 'staff', $staff);

        Sanctum::actingAs($ana);
        $this->assertSame([], $this->notices());
        $this->postJson('/api/voucher', ['code' => $voucher->code])->assertOk();
        $this->travel(1)->minutes();
        $ana->refresh()->grantPremium(PlanPeriod::Monthly, 'voucher', $staff);
        $end = $ana->refresh()->plan_expires_at;
        $this->assertSame(['You received Premium', 'Voucher redeemed'], $this->notices());
        $this->getJson('/api/news')->assertJsonPath('notices.0.body', 'The ScanDoc team gave you Premium. Your monthly Premium is active until {date}.')
            ->assertJsonPath('notices.0.date', $end->toIso8601String())->assertJsonPath('notices.0.kind', 'premium')
            ->assertJsonPath('notices.1.body', 'Your weekly Premium is active until {date}.');

        // Three days before the end, and once it has ended.
        $this->travelTo($end->copy()->subDays(3)->subMinute());
        $this->assertSame('You received Premium', $this->notices()[0]);
        $this->travelTo($end->copy()->subDays(3)->addMinute());
        $this->assertSame('Your Premium ends soon', $this->notices()[0]);
        $this->travelTo($end->copy()->addMinute());
        $this->assertSame(['Your Premium has ended', 'You received Premium', 'Voucher redeemed'], $this->notices());
        $this->getJson('/api/news')->assertJsonPath('notices.0.open', 'plans');

        $ana->grantPremium(PlanPeriod::Permanent, 'staff', $staff);
        $this->travel(1)->minutes();
        $this->deleteJson('/api/subscription')->assertOk();
        $this->travel(1)->minutes();
        $ana->refresh()->grantPremium(PlanPeriod::Yearly, 'purchase', amountCents: 123800);
        $this->travel(1)->minutes();
        $ana->refresh()->endPremium('staff', $staff);
        $this->assertSame(['Premium ended', 'Premium bought', 'Premium cancelled', 'You received Premium'], array_slice($this->notices(), 0, 4));
        $this->getJson('/api/news')->assertJsonPath('notices.1.body', 'You paid ₱1,238. Your yearly Premium is active until {date}.')
            ->assertJsonPath('notices.3.body', 'The ScanDoc team gave you Premium. Your Premium never expires.');

        $this->travel(91)->days();
        $this->assertSame([], $this->notices());
    }

    public function test_people_are_told_about_strangers_in_their_account(): void
    {
        $ana = User::factory()->create();
        $login = fn (string $phone, string $password = 'password') => $this->postJson('/api/auth/login',
            ['email' => $ana->email, 'password' => $password, 'device_name' => 'x'], $this->phone($phone));
        $login('a')->assertOk();
        $this->travel(1)->hours();
        $login('b')->assertOk();
        $login('b')->assertOk();
        // Signs of cheating are for staff only.
        Activity::create(['user_id' => $ana->id, 'type' => 'modified_app', 'unusual' => true]);

        $this->withToken($ana->createToken('x')->plainTextToken);
        $this->assertSame(['Login on a new phone'], array_unique($this->notices($this->phone('a'))));
        $this->assertSame([], $this->notices($this->phone('b')), 'the new phone itself');

        $this->travel(1)->hours();
        $this->putJson('/api/me/password', ['current_password' => 'password', 'password' => 'a-new-secret-1'], $this->phone('a'))->assertNoContent();
        $this->assertSame('Your password was changed', $this->notices($this->phone('a'))[0]);
        $this->getJson('/api/news', $this->phone('a'))->assertJsonPath('notices.0.open', 'logins')->assertJsonPath('notices.0.date', null);
        $this->getJson('/api/me/logins')->assertJsonPath('data.0.type', 'password_changed')->assertJsonPath('data.0.unusual', false);
    }

    public function test_memos_say_which_staff_wrote_them(): void
    {
        $moderator = User::factory()->moderator()->create();
        Sanctum::actingAs($moderator);
        $this->postJson('/api/admin/memos', ['title' => 'One', 'body' => 'x'])->assertCreated()->assertJsonPath('from', 'moderator');
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->postJson('/api/admin/memos', ['title' => 'Two', 'body' => 'x'])->assertCreated()->assertJsonPath('from', 'admin');
        $this->getJson('/api/news')->assertJsonPath('memos.0.from', 'admin')->assertJsonPath('memos.1.from', 'moderator')
            ->assertJsonMissingPath('memos.0.created_by');

        $moderator->forceFill(['role' => 'user'])->save();
        $this->getJson('/api/admin/memos')->assertJsonPath('data.1.from', null);
    }

    public function test_memos_reach_people_with_an_account(): void
    {
        Sanctum::actingAs(User::factory()->moderator()->create());
        $id = $this->postJson('/api/admin/memos', ['title' => 'Holiday', 'body' => 'We are away until Monday.'])->assertCreated()->json('id');
        $this->getJson('/api/news')->assertJsonPath('memos.0.title', 'Holiday');
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/news')->assertJsonPath('memos', []);

        Sanctum::actingAs(User::factory()->moderator()->create());
        $this->deleteJson("/api/admin/memos/$id")->assertNoContent();
        $this->getJson('/api/news')->assertJsonPath('memos', []);
    }

    public function test_banners_are_shown_to_everyone_until_they_end(): void
    {
        Sanctum::actingAs(User::factory()->moderator()->create());
        $post = fn (array $data) => $this->post('/api/admin/banners', $data, ['Accept' => 'application/json']);
        $id = $post(['picture' => $this->picture(), 'link' => 'https://example.com/promo', 'days' => 7])
            ->assertCreated()->assertJsonPath('width', 2)->assertJsonPath('height', 1)->assertJsonMissingPath('image')->json('id');
        $post(['picture' => $this->picture(), 'link' => 'javascript:alert(1)'])->assertJsonValidationErrors('link');
        $post(['picture' => UploadedFile::fake()->createWithContent('x.jpg', '<?php')])->assertJsonValidationErrors('picture');

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/news')->assertJsonPath('banners.0.id', $id)->assertJsonCount(1, 'banners')->assertJsonMissingPath('banners.0.image');
        $this->get("/api/banners/$id")->assertOk()->assertHeader('Content-Type', 'image/jpeg')
            ->assertContent($this->picture()->getContent());
        $this->travel(8)->days();
        $this->getJson('/api/news')->assertJsonPath('banners', []);

        Sanctum::actingAs(User::factory()->moderator()->create());
        $this->deleteJson("/api/admin/banners/$id")->assertNoContent();
        $this->assertSame(0, Banner::count());
    }

    public function test_the_news_is_read_from_the_database_once_a_minute(): void
    {
        $reads = 0;
        DB::listen(function (QueryExecuted $query) use (&$reads): void {
            $reads++;
        });

        $this->getJson('/api/news')->assertOk();
        $this->assertGreaterThan(0, $reads);
        $reads = 0;
        $first = $this->getJson('/api/news')->assertOk()->json();
        $this->assertSame(0, $reads);

        // What staff change shows right away.
        Release::create(['version' => '9.0.0', 'link' => 'https://example.com/app.apk']);
        $this->assertNull($first['release']);
        $this->getJson('/api/news')->assertJsonPath('release.version', '9.0.0');

        // Anything else within a minute.
        $reads = 0;
        $this->travel(61)->seconds();
        $this->getJson('/api/news')->assertOk();
        $this->assertGreaterThan(0, $reads);
    }

    public function test_the_newest_release_is_announced(): void
    {
        Sanctum::actingAs(User::factory()->moderator()->create());
        $this->postJson('/api/admin/releases', ['version' => 'new', 'link' => 'https://example.com'])->assertJsonValidationErrors('version');
        $this->postJson('/api/admin/releases', ['version' => '0.3.0', 'link' => 'http://example.com'])->assertJsonValidationErrors('link');
        $this->postJson('/api/admin/releases', ['version' => '0.3.0', 'link' => 'https://example.com/3.apk'])->assertCreated();
        $id = $this->postJson('/api/admin/releases', ['version' => '0.3.1', 'link' => 'https://example.com/31.apk', 'notes' => 'Faster'])->json('id');
        $this->getJson('/api/news')->assertJsonPath('release.version', '0.3.1')->assertJsonPath('release.notes', 'Faster');
        $this->deleteJson("/api/admin/releases/$id")->assertNoContent();
        $this->getJson('/api/news')->assertJsonPath('release.version', '0.3.0');
    }

    #[DataProvider('staffPages')]
    public function test_only_staff_can_change_the_news(string $page): void
    {
        Memo::create(['title' => 'x', 'body' => 'x']);
        Banner::create(['image' => 'x', 'width' => 1, 'height' => 1]);
        Release::create(['version' => '1.0.0', 'link' => 'https://example.com']);

        $this->getJson("/api/admin/$page")->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/admin/$page")->assertForbidden();
        $this->postJson("/api/admin/$page")->assertForbidden();
        $this->deleteJson("/api/admin/$page/1")->assertForbidden();
    }

    /**
     * @return list<array{string}>
     */
    public static function staffPages(): array
    {
        return [['discounts'], ['memos'], ['banners'], ['releases']];
    }
}
