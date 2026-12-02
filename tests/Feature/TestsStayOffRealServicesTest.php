<?php

namespace Tests\Feature;

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A test run reads `.env`, and a developer's `.env` can hold the keys of real services: the suite used to send every forum reply it
 * posted to that Pusher app. `phpunit.xml` blanks each setting that would let a test reach a service (docs/development.md), and this
 * keeps it that way.
 *
 * On a machine whose `.env` has no keys (CI's copy of `.env.example`) the settings are empty whatever `phpunit.xml` says, so the test
 * that reads the file is the one that catches a missing line there.
 */
class TestsStayOffRealServicesTest extends TestCase
{
    /** A setting with such a name is a credential, or says where a message is to go. */
    private const CREDENTIAL = '/(_KEY|_KEY_ID|_SECRET|_TOKEN|_PASSWORD|_WEBHOOK_URL|_CHANNEL_ID)$/';

    /** Settings that switch a service on, or address one, without a name that says so. */
    private const ALSO = [
        'AWS_BUCKET', 'AWS_ENDPOINT', 'DISCORD_APPLICATION_ID', 'DISCORD_FORUM_RSS_URL', 'DISCORD_GUILD_ID',
        'DISCORD_OTEL_EXPORTER_OTLP_ENDPOINT', 'MAIL_URL', 'MAIL_USERNAME', 'PAPERTRAIL_URL', 'PUSHER_APP_ID', 'TEBEX_PROJECT_ID',
    ];

    /** Names that look like a credential and reach nothing in a test run, with why. */
    private const NEEDS_NOTHING = [
        'APP_KEY' => 'the application\'s own key, which a run needs',
        'DB_PASSWORD' => 'the database of a run is SQLite in memory',
        'MEMCACHED_PASSWORD' => 'the cache of a run is an array',
        'REDIS_PASSWORD' => 'the cache, the sessions and the queue of a run do not use Redis',
        'SEARCH_MEILISEARCH_CIRCUIT_CACHE_KEY' => 'the name of a cache entry',
    ];

    /**
     * @return array<string, array{string}>
     */
    public static function credentials(): array
    {
        $keys = [
            'broadcasting.connections.ably.key',
            'broadcasting.connections.pusher.app_id',
            'broadcasting.connections.pusher.key',
            'broadcasting.connections.pusher.secret',
            'cashier.key',
            'cashier.secret',
            'cashier.webhook.cli_secret',
            'cashier.webhook.secret',
            'discord.application_id',
            'discord.bot_shared_secret',
            'discord.bot_token',
            'discord.default_webhook_url',
            'discord.forum_crosspost_webhook_url',
            'discord.guild_id',
            'discord.moderation_channel_id',
            'discord.moderation_webhook_url',
            'discord.support_ticket_webhook_url',
            'filesystems.disks.s3.key',
            'filesystems.disks.s3.secret',
            'logging.channels.slack.url',
            'mail.mailers.smtp.password',
            'mail.mailers.smtp.url',
            'mail.mailers.smtp.username',
            'scout.meilisearch.key',
            'services.postmark.key',
            'services.resend.key',
            'services.slack.notifications.bot_user_oauth_token',
            'services.stripe.secret',
            'services.stripe.webhook_secret',
            'tebex.private_key',
            'tebex.public_token',
            'tebex.webhook.secret',
        ];

        return array_combine($keys, array_map(fn (string $key): array => [$key], $keys));
    }

    #[Test]
    #[DataProvider('credentials')]
    public function a_test_run_has_no_credential_for_an_outside_service(string $key): void
    {
        // A key that no longer exists would pass for being empty.
        $this->assertTrue(config()->has($key), "There is no {$key} setting: this list is out of date.");

        // The value is not part of the message: it would be somebody's real key.
        $this->assertTrue(blank(config($key)), "{$key} has a value in a test run. Blank the setting it is read from in phpunit.xml.");
    }

    #[Test]
    public function a_test_run_sends_nothing_out_by_default(): void
    {
        $this->assertSame('log', config('broadcasting.default'));
        $this->assertSame('array', config('mail.default'));
        $this->assertSame('database', config('search.driver'));
        $this->assertSame('local', config('filesystems.default'));
        $this->assertSame('stack', config('logging.default'));
        $this->assertSame(['single'], config('logging.channels.stack.channels'));
    }

    #[Test]
    public function every_credential_a_config_file_reads_is_set_by_phpunit_xml(): void
    {
        $pinned = $this->pinned();
        $names = $this->namesTheConfigurationReads();
        $credentials = array_values(array_filter(
            $names,
            fn (string $name): bool => preg_match(self::CREDENTIAL, $name) === 1 || in_array($name, self::ALSO, true),
        ));

        // Were the files not read, there would be nothing to miss.
        $this->assertContains('PUSHER_APP_SECRET', $credentials);
        $this->assertContains('DISCORD_SUPPORT_TICKET_WEBHOOK_URL', $credentials);

        $missing = array_values(array_diff($credentials, array_keys($pinned), array_keys(self::NEEDS_NOTHING)));

        $this->assertSame([], $missing, 'phpunit.xml leaves these to .env, so a test run could use a real one. Add <env name="…" value="" force="true"/> for each (or say in NEEDS_NOTHING why it cannot reach anything).');

        // And what it sets them to is nothing, or a value that is visibly made up.
        foreach (array_intersect_key($pinned, array_flip($credentials)) as $name => $value) {
            $this->assertTrue($value === '' || str_starts_with($value, 'phpunit-'), "phpunit.xml gives {$name} a value that is neither empty nor made up.");
        }
    }

    #[Test]
    public function a_request_a_test_has_not_faked_is_not_sent(): void
    {
        $this->expectException(StrayRequestException::class);

        // A name nobody can register, so that nothing leaves the machine were the guard gone.
        Http::get('https://stray.invalid/');
    }

    /**
     * The settings phpunit.xml gives a value that `.env` and the shell cannot change.
     *
     * @return array<string, string>
     */
    private function pinned(): array
    {
        $xml = simplexml_load_file(base_path('phpunit.xml'));
        $this->assertNotFalse($xml);
        $pinned = [];

        foreach ($xml->xpath('//php/env[@force="true"]') ?: [] as $env) {
            $pinned[(string) $env['name']] = (string) $env['value'];
        }

        return $pinned;
    }

    /**
     * Every name the application's configuration, and the Discord package's, asks the environment for.
     *
     * @return list<string>
     */
    private function namesTheConfigurationReads(): array
    {
        $files = array_merge(
            glob(base_path('config/*.php')) ?: [],
            glob(base_path('vendor/metagrenade/*/laravel/config/*.php')) ?: [],
        );
        $names = [];

        foreach ($files as $file) {
            preg_match_all('/\b(?:env|EnvNumber::\w+)\(\s*\'([A-Z0-9_]+)\'/', (string) file_get_contents($file), $matches);
            $names = array_merge($names, $matches[1]);
        }

        return array_values(array_unique($names));
    }
}
