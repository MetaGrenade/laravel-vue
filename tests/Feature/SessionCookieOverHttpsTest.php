<?php

namespace Tests\Feature;

use Dotenv\Dotenv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * With SESSION_SECURE_COOKIE left out, the session and XSRF cookies are marked Secure on every request that came over HTTPS and not on
 * plain HTTP: a site on a laptop works, and a live site is safe without being told. `.env.example` used to say `false`, which turns
 * that off, so a live site made from it sent its session cookie without Secure unless someone remembered to change the line.
 */
class SessionCookieOverHttpsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_example_environment_does_not_switch_secure_cookies_off(): void
    {
        $values = Dotenv::parse((string) file_get_contents(base_path('.env.example')));

        $this->assertArrayNotHasKey(
            'SESSION_SECURE_COOKIE',
            $values,
            'Leave SESSION_SECURE_COOKIE out of .env.example (commented): left out, the cookie is Secure whenever the request is HTTPS.',
        );
    }

    #[Test]
    public function left_out_the_cookies_are_secure_over_https_and_not_over_http(): void
    {
        config(['session.secure' => null]);

        $https = $this->get('https://localhost/login');
        $this->assertTrue($this->cookie($https->baseResponse, (string) config('session.cookie'))->isSecure());
        $this->assertTrue($this->cookie($https->baseResponse, 'XSRF-TOKEN')->isSecure());

        $http = $this->get('http://localhost/login');
        $this->assertFalse($this->cookie($http->baseResponse, (string) config('session.cookie'))->isSecure());
    }

    private function cookie(Response $response, string $name): Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie;
            }
        }

        $this->fail("The response set no {$name} cookie.");
    }
}
