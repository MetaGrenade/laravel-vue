<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use App\Notifications\AccountBanned;
use App\Support\Impersonation\Impersonation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * One clock for a member, on every page and in every email (docs/i18n.md, "Time zones").
 *
 * The member's saved zone is the one every time is written in. A member who never chose one is given the browser's zone, once, when they
 * sign up or on the first page they open signed in; a zone the member chose, or one the site already stored, is never written over.
 */
class TimeZoneTest extends TestCase
{
    use RefreshDatabase;

    private function register(array $extra = []): void
    {
        $this->post('/register', [
            'nickname' => 'Zoe Zone',
            'email' => 'zoe@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            ...$extra,
        ])->assertRedirect(route('dashboard', absolute: false));
    }

    private function detect(mixed $zone): TestResponse
    {
        return $this->postJson(route('settings.time-zone.detected'), ['timezone' => $zone]);
    }

    #[Test]
    public function signing_up_stores_the_browsers_zone(): void
    {
        $this->register(['timezone' => 'America/Denver']);

        $user = User::where('email', 'zoe@example.com')->firstOrFail();
        $this->assertSame('America/Denver', $user->timezone);
        $this->assertSame(User::TIMEZONE_FROM_BROWSER, $user->timezone_source);
    }

    #[Test]
    public function a_zone_that_is_not_one_does_not_stop_a_sign_up_and_is_not_stored(): void
    {
        $this->register(['timezone' => 'Mars/Olympus_Mons']);

        $user = User::where('email', 'zoe@example.com')->firstOrFail();
        $this->assertSame('UTC', $user->timezone);
        $this->assertNull($user->timezone_source);
    }

    #[Test]
    public function the_first_signed_in_page_stores_the_browsers_zone_once(): void
    {
        $user = User::factory()->create();
        $this->assertNull($user->fresh()->timezone_source);

        $this->actingAs($user);
        $this->detect('Asia/Tokyo')->assertNoContent();

        $user->refresh();
        $this->assertSame('Asia/Tokyo', $user->timezone);
        $this->assertSame(User::TIMEZONE_FROM_BROWSER, $user->timezone_source);

        // Another browser, on another clock, later: the zone stored first stays. The member changes it in Settings.
        $this->detect('Europe/Paris')->assertNoContent();
        $this->assertSame('Asia/Tokyo', $user->fresh()->timezone);
    }

    #[Test]
    public function a_zone_the_member_chose_is_never_written_over(): void
    {
        $user = User::factory()->create(['timezone' => 'Australia/Sydney']);
        $user->forceFill(['timezone_source' => User::TIMEZONE_CHOSEN])->save();

        $this->actingAs($user);
        $this->detect('America/Denver')->assertNoContent();

        $this->assertSame('Australia/Sydney', $user->fresh()->timezone);
        $this->assertSame(User::TIMEZONE_CHOSEN, $user->fresh()->timezone_source);
    }

    #[Test]
    public function a_zone_that_is_not_one_is_refused(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        foreach (['Mars/Olympus_Mons', '', 'utc; drop table users', ['Europe/Paris'], 7, str_repeat('Europe/', 30)] as $zone) {
            $this->detect($zone)->assertUnprocessable()->assertJsonValidationErrors('timezone');
        }

        $this->assertSame('UTC', $user->fresh()->timezone);
        $this->assertNull($user->fresh()->timezone_source);
    }

    #[Test]
    public function an_old_name_for_a_zone_is_stored_under_its_current_name(): void
    {
        // Some browsers still give India's zone its old name, which PHP's list of zones does not hold.
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->detect('Asia/Calcutta')->assertNoContent();

        $this->assertSame('Asia/Kolkata', $user->fresh()->timezone);
    }

    #[Test]
    public function a_guest_has_no_zone_to_store(): void
    {
        $this->detect('Europe/Paris')->assertUnauthorized();
    }

    #[Test]
    public function the_page_is_told_the_members_zone_and_whether_to_send_the_browsers(): void
    {
        $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('timeZone', null)->where('detectTimeZone', false));

        $user = User::factory()->create();
        $this->actingAs($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('timeZone', null)->where('detectTimeZone', true));

        $user->forceFill(['timezone' => 'Asia/Tokyo', 'timezone_source' => User::TIMEZONE_FROM_BROWSER])->save();
        $this->actingAs($user->fresh())->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('timeZone', 'Asia/Tokyo')->where('detectTimeZone', false));
    }

    #[Test]
    public function a_staff_member_viewing_as_a_customer_does_not_give_the_customer_their_own_zone(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin'));
        $customer = User::factory()->create();

        $this->actingAs($admin)->withSession([Impersonation::SESSION_KEY => [
            'admin_id' => $admin->id,
            'user_id' => $customer->id,
            'reason' => 'Ticket 4411',
            'started_at' => now()->getTimestamp(),
            'expires_at' => now()->addMinutes(30)->getTimestamp(),
            'views' => 0,
        ]]);

        $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('detectTimeZone', false));

        $this->assertNull($customer->fresh()->timezone_source);
    }

    #[Test]
    public function choosing_a_zone_in_settings_marks_it_chosen(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['timezone' => 'Asia/Tokyo', 'timezone_source' => User::TIMEZONE_FROM_BROWSER])->save();

        // Saving the profile with the zone as it was leaves it as the browser's.
        $this->actingAs($user)->patch('/settings/profile', [
            'nickname' => $user->nickname,
            'email' => $user->email,
            'timezone' => 'Asia/Tokyo',
        ])->assertSessionHasNoErrors()->assertRedirect('/settings/profile');
        $this->assertSame(User::TIMEZONE_FROM_BROWSER, $user->fresh()->timezone_source);

        $this->actingAs($user)->patch('/settings/profile', [
            'nickname' => $user->nickname,
            'email' => $user->email,
            'timezone' => 'Europe/Lisbon',
        ])->assertSessionHasNoErrors()->assertRedirect('/settings/profile');

        $this->assertSame('Europe/Lisbon', $user->fresh()->timezone);
        $this->assertSame(User::TIMEZONE_CHOSEN, $user->fresh()->timezone_source);

        $this->detect('America/Denver')->assertNoContent();
        $this->assertSame('Europe/Lisbon', $user->fresh()->timezone);
    }

    #[Test]
    public function an_email_writes_times_in_the_saved_zone(): void
    {
        $user = User::factory()->create(['timezone' => 'Asia/Tokyo']);

        $mail = (new AccountBanned('Spam', CarbonImmutable::parse('2027-01-10 12:00:00', 'UTC')))->toMail($user);

        // 12:00 UTC is 21:00 in Tokyo.
        $this->assertStringContainsString('Sun, Jan 10, 2027 9:00 PM', implode(' ', $mail->introLines));
    }
}
