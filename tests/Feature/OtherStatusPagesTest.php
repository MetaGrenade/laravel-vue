<?php

namespace Tests\Feature;

use App\Models\DataExport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Tests\TestCase;

/**
 * What a full page load sees when the answer is a status that has no view of its own (docs/error-pages.md): a link that has expired (410),
 * an address that only takes a form (405), and the rest. They used to get the framework's last resort, an unstyled "Oops! An Error
 * Occurred ... Something is broken. Please let us know what you were doing", which blamed the site and had no way back.
 */
class OtherStatusPagesTest extends TestCase
{
    use RefreshDatabase;

    private const LAST_RESORT = 'Something is broken';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        Route::middleware('web')->group(function () {
            Route::get('/_other/gone', fn () => abort(410));
            Route::get('/_other/gone-said', fn () => abort(410, 'The downloads for this order have expired.'));
            Route::get('/_other/bad', fn () => abort(400));
            Route::get('/_other/bad-said', fn () => throw new BadRequestHttpException('Invalid Host header for secret-host.internal'));
            Route::get('/_other/too-large', fn () => abort(413));
            Route::get('/_other/teapot', fn () => abort(418));
            Route::get('/_other/bad-gateway', fn () => abort(502));
            Route::post('/_other/form-only', fn () => 'ok');
        });
    }

    #[Test]
    public function an_expired_data_export_link_is_a_page_of_the_site_that_says_what_to_do(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $export = DataExport::factory()->for($user)->completed()->create([
            'file_path' => "exports/user-{$user->id}-old.zip",
            'completed_at' => now()->subMinutes(DataExport::DOWNLOAD_TTL_MINUTES + 1),
        ]);
        Storage::disk('local')->put($export->file_path, 'contents');

        $link = URL::temporarySignedRoute('privacy.exports.download', now()->addMinutes(5), ['export' => $export->id]);

        $this->actingAs($user)
            ->get($link)
            ->assertStatus(410)
            ->assertSee('<p class="mf-error__code">', false)
            ->assertSee('This link has expired or is no longer available.')
            ->assertSee('This copy of your data has expired. Request a new one on the Privacy settings page.')
            ->assertSee('Go to the homepage')
            ->assertDontSee(self::LAST_RESORT);
    }

    #[Test]
    public function an_address_that_only_takes_a_form_says_so_and_keeps_its_allow_header(): void
    {
        $this->get('/_other/form-only')
            ->assertStatus(405)
            ->assertHeader('Allow', 'POST')
            ->assertSee('This address cannot be opened this way.')
            ->assertSee('Go to the homepage')
            ->assertSee('<title>Method Not Allowed</title>', false)
            ->assertDontSee(self::LAST_RESORT)
            // The framework's own sentence names the method and the route; it is not for the person.
            ->assertDontSee('The GET method is not supported');

        // The sign-out address of the app itself: a link that was typed or bookmarked.
        $this->get('/logout')->assertStatus(405)->assertSee('This address cannot be opened this way.')->assertDontSee(self::LAST_RESORT);
    }

    #[Test]
    public function the_words_of_an_abort_are_shown_and_the_frameworks_are_not(): void
    {
        $this->get('/_other/gone-said')
            ->assertStatus(410)
            ->assertSee('This link has expired or is no longer available.')
            ->assertSee('The downloads for this order have expired.');

        $this->get('/_other/bad-said')
            ->assertStatus(400)
            ->assertSee('That request could not be understood.')
            ->assertDontSee('secret-host.internal')
            ->assertDontSee(self::LAST_RESORT);

        // No words given: nothing under the heading but the way home, not the status text said twice.
        $this->get('/_other/gone')->assertStatus(410)->assertDontSee('<p>Gone</p>', false);
    }

    #[Test]
    public function a_status_that_has_no_words_of_its_own_still_gets_the_page_with_the_general_hint(): void
    {
        $this->get('/_other/teapot')
            ->assertStatus(418)
            ->assertSee('Go back and try again.')
            ->assertSee('Go to the homepage')
            ->assertSee('<title>I&#039;m a teapot</title>', false)
            ->assertDontSee(self::LAST_RESORT);

        $this->get('/_other/bad-gateway')
            ->assertStatus(502)
            ->assertSee('Go back and try again.')
            ->assertSee('<title>Bad Gateway</title>', false)
            ->assertDontSee(self::LAST_RESORT);

        $this->get('/_other/too-large')->assertStatus(413)->assertSee('What was sent is too large.')->assertDontSee(self::LAST_RESORT);
    }

    #[Test]
    public function the_page_shows_the_status_as_its_code(): void
    {
        foreach ([400, 405, 410, 413, 418, 502] as $status) {
            $path = match ($status) {
                400 => '/_other/bad', 405 => '/_other/form-only', 410 => '/_other/gone', 413 => '/_other/too-large',
                418 => '/_other/teapot', 502 => '/_other/bad-gateway',
            };

            $this->get($path)->assertStatus($status)->assertSeeInOrder(['mf-error__code', (string) $status], false);
        }
    }

    #[Test]
    public function a_request_for_json_still_gets_json(): void
    {
        $this->getJson('/_other/gone-said')->assertStatus(410)->assertJsonPath('message', 'The downloads for this order have expired.');
        $this->getJson('/_other/form-only')->assertStatus(405)->assertJsonStructure(['message']);
    }
}
