<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\DataExport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What somebody sees when a link that was signed for them no longer works (docs/error-pages.md): the one that confirms an email address
 * is good for an hour, the one to a data export for thirty minutes, a download for thirty. The framework answers each with a 403 and
 * "Invalid signature.", which the page headed with "Your account cannot open this page." (there is nothing wrong with the account).
 */
class ExpiredLinksTest extends TestCase
{
    use RefreshDatabase;

    private const BLAMES_THE_ACCOUNT = 'Your account cannot open this page.';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        Storage::fake('local');
    }

    private function verificationLink(User $user, $expiry = null): string
    {
        return URL::temporarySignedRoute('verification.verify', $expiry ?? now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1($user->email)]);
    }

    /** The link in the email about a data export: signed, good for thirty minutes. */
    private function exportLink(User $user, $expiry = null): string
    {
        $export = DataExport::factory()->for($user)->completed()->create(['file_path' => "exports/user-{$user->id}-mail.zip", 'completed_at' => now()]);
        Storage::disk('local')->put($export->file_path, 'contents');

        return URL::temporarySignedRoute('privacy.exports.download', $expiry ?? now()->addMinutes(30), ['export' => $export->id]);
    }

    /** The headers the Inertia client sends with a visit. */
    private function visit(): array
    {
        return [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            'Accept' => 'text/html, application/xhtml+xml',
        ];
    }

    #[Test]
    public function an_expired_verification_link_goes_to_the_page_that_sends_a_new_one_and_says_it_expired(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)
            ->get($this->verificationLink($user, now()->subMinute()))
            ->assertRedirect(route('verification.notice'))
            ->assertSessionHas('status', 'verification-link-expired');

        $this->assertFalse($user->fresh()->hasVerifiedEmail());

        $this->get(route('verification.notice'), $this->visit())
            ->assertOk()
            ->assertJsonPath('component', 'auth/VerifyEmail')
            ->assertJsonPath('props.status', 'verification-link-expired');
    }

    #[Test]
    public function a_changed_verification_link_is_treated_the_same(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)
            ->get($this->verificationLink($user).'x')
            ->assertRedirect(route('verification.notice'))
            ->assertSessionHas('status', 'verification-link-expired');
    }

    #[Test]
    public function a_member_who_is_already_confirmed_is_not_told_a_link_expired(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get($this->verificationLink($user, now()->subMinute()))
            ->assertRedirect(route('verification.notice'))
            ->assertSessionMissing('status');

        // The page behind the redirect sends somebody who is confirmed on to the dashboard.
        $this->get(route('verification.notice'))->assertRedirect(route('dashboard', absolute: false));
    }

    #[Test]
    public function a_link_that_is_still_good_confirms_the_address_as_it_did(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get($this->verificationLink($user))->assertRedirect(route('dashboard', absolute: false).'?verified=1');

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    #[Test]
    public function the_link_of_another_member_is_still_refused_as_not_theirs(): void
    {
        $user = User::factory()->unverified()->create();
        $other = User::factory()->unverified()->create();

        $this->actingAs($user)
            ->get($this->verificationLink($other))
            ->assertStatus(403)
            ->assertSee(self::BLAMES_THE_ACCOUNT);

        $this->assertFalse($other->fresh()->hasVerifiedEmail());
    }

    #[Test]
    public function any_other_link_that_has_expired_or_been_changed_says_so_and_does_not_blame_the_account(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get($this->exportLink($user, now()->subMinute()))
            ->assertStatus(403)
            ->assertSee('This link has expired or has been changed.')
            ->assertSee('Ask for a new link, or open the page it came from again.')
            ->assertSee('Go to the homepage')
            ->assertDontSee(self::BLAMES_THE_ACCOUNT)
            ->assertDontSee('Invalid signature');

        // A link that was changed on the way (a mail client that cut it short, a character lost) is the same to the person.
        $this->get($this->exportLink($user).'x')->assertStatus(403)->assertSee('This link has expired or has been changed.');

        // A good link is a good link.
        $this->get($this->exportLink($user))->assertOk();
    }

    #[Test]
    public function a_visit_inside_the_app_gets_the_same_words_on_the_error_page(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get($this->exportLink($user, now()->subMinute()), $this->visit())
            ->assertStatus(403)
            ->assertJsonPath('component', 'Error')
            ->assertJsonPath('props.status', 403)
            ->assertJsonPath('props.hint', 'This link has expired or has been changed.')
            ->assertJsonPath('props.detail', 'Ask for a new link, or open the page it came from again.');
    }

    #[Test]
    public function a_refusal_that_is_not_a_link_keeps_its_own_words(): void
    {
        Route::middleware('web')->get('/_links/locked', fn () => abort(403, 'This thread is locked.'));

        $this->get('/_links/locked')->assertStatus(403)->assertSee(self::BLAMES_THE_ACCOUNT)->assertSee('This thread is locked.');

        $this->get('/_links/locked', $this->visit())
            ->assertJsonPath('props.hint', self::BLAMES_THE_ACCOUNT)
            ->assertJsonPath('props.detail', 'This thread is locked.');
    }

    #[Test]
    public function a_request_for_json_still_gets_json(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson($this->exportLink($user, now()->subMinute()))->assertStatus(403)->assertJsonPath('message', 'Invalid signature.');

        // A client that asks for JSON is not sent to a page, even for the link that confirms an address.
        $this->actingAs($user)->getJson($this->verificationLink($user, now()->subMinute()))->assertStatus(403)->assertJsonPath('message', 'Invalid signature.');
    }
}
