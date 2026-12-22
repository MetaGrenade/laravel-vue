<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use App\Support\Security\TwoFactorAuthenticator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Setting two-factor up shows a QR code for the authenticator app to scan. The code is drawn on the server, as an SVG in the page (a
 * `data:` address), because the `otpauth://` link it holds carries the secret: drawing it with a QR website or a script from elsewhere
 * would hand the secret to them. Before, the page had no code and told members to paste the link into "any QR code generator".
 * docs/two-factor.md, "Turning it on".
 */
class TwoFactorQrCodeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A member half-way through a setup: the secret is made, the code not yet given.
     *
     * @return array{User, string}
     */
    private function settingUp(): array
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('security.mfa.store'))
            ->assertRedirect();

        $user->refresh();
        $secret = TwoFactorAuthenticator::decryptSecret($user->two_factor_secret);
        $this->assertNotNull($secret);

        return [$user, $secret];
    }

    private function svgOf(string $dataUri): string
    {
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $dataUri);

        return (string) base64_decode(substr($dataUri, strlen('data:image/svg+xml;base64,')), true);
    }

    #[Test]
    public function a_setup_shows_an_svg_qr_code_drawn_by_the_site(): void
    {
        [, $secret] = $this->settingUp();

        $this->get(route('security.edit'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('pendingSecret', $secret)
                ->where('qrCodeSvg', function (string $uri) use ($secret): bool {
                    $svg = $this->svgOf($uri);

                    $this->assertStringContainsString('<svg', $svg);
                    $this->assertStringContainsString('<path', $svg, 'the modules are drawn');
                    // The picture is the code, not text: the secret is not written in it, and it loads nothing from anywhere.
                    $this->assertStringNotContainsString($secret, $svg);
                    $this->assertDoesNotMatchRegularExpression('#(href|src)=["\']https?://#i', $svg);

                    return true;
                }));
    }

    #[Test]
    public function the_secret_is_in_no_address_outside_the_site(): void
    {
        [, $secret] = $this->settingUp();

        $html = (string) $this->get(route('security.edit'))->assertOk()->getContent();

        $this->assertStringContainsString($secret, $html, 'the secret is shown, to type in by hand');

        preg_match_all('#https?://[^\s"\'<>]+#i', html_entity_decode($html), $matches);

        foreach ($matches[0] as $url) {
            $this->assertStringNotContainsString($secret, urldecode($url), "the secret is in {$url}");
            $this->assertStringNotContainsStringIgnoringCase('otpauth', urldecode($url), "the setup link is in {$url}");
        }
    }

    #[Test]
    public function the_page_no_longer_sends_members_to_a_qr_website(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/settings/Security.vue'));

        $this->assertStringNotContainsString('QR code generator', $page);
        $this->assertStringContainsString('qrCodeSvg', $page);
    }

    #[Test]
    public function there_is_no_qr_code_without_a_setup_waiting(): void
    {
        $this->actingAs(User::factory()->create())->get(route('security.edit'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('qrCodeSvg', null));
    }

    #[Test]
    public function the_code_holds_the_setup_link(): void
    {
        [$user, $secret] = $this->settingUp();

        // The same link the page shows under the code: scanning it and typing the key in give the same account.
        $svg = TwoFactorAuthenticator::makeQrCodeSvg(TwoFactorAuthenticator::makeQrCodeUrl($user, $secret));
        $other = TwoFactorAuthenticator::makeQrCodeSvg(TwoFactorAuthenticator::makeQrCodeUrl($user, $secret.'A'));

        $this->assertNotSame($this->svgOf($svg), $this->svgOf($other), 'a different link draws a different code');
    }
}
