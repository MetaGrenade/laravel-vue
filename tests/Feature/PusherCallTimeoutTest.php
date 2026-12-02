<?php

namespace Tests\Feature;

use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Pusher\Pusher;
use ReflectionProperty;
use Tests\TestCase;

/**
 * How long the site waits for Pusher (`PUSHER_TIMEOUT`, `PUSHER_CONNECT_TIMEOUT`, `PUSHER_VERIFY_SSL`, `PUSHER_CA_BUNDLE`;
 * config/broadcasting.php, docs/configuration.md, docs/realtime.md).
 *
 * The live update of a reply is sent in the request that posts it, so a Pusher that takes the connection and says nothing held the
 * author's page for as long as the library waits: 30 seconds, both for the answer and (Laravel's own limits) 10 for the connection.
 * And the library sends its own limit with every request, which outranks a limit given to the HTTP client: a timeout set on the client
 * is not enough, and has to be set as the library's `timeout` option.
 *
 * `PUSHER_VERIFY_SSL` and `PUSHER_CA_BUNDLE` were set under the connection's `options`, where the library ignores them, and not
 * under `client_options`, where Laravel reads them: neither did anything.
 *
 * The server here is a socket that is listening and never answers (the operating system accepts the connection and nobody reads it).
 * Every test that could wait for ever looks at the limit before it calls, so a missing limit fails the test and does not hang it.
 */
class PusherCallTimeoutTest extends TestCase
{
    /** @var resource|null */
    private $server = null;

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            fclose($this->server);
        }

        parent::tearDown();
    }

    /** @return int the port of a server that accepts connections and never says a word */
    private function silentServer(): int
    {
        $this->server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertIsResource($this->server, "No socket to listen on: $error");

        return (int) substr((string) strrchr((string) stream_socket_get_name($this->server, false), ':'), 1);
    }

    /**
     * The connection's settings from the real config file for one set of environment settings, in a bare PHP process: only the
     * environment given here is seen, so a `.env` on this machine cannot answer for it.
     *
     * @param  array<string, string>  $environment  A setting that is left out is not in the environment.
     * @return array{timeout: mixed, connect_timeout: mixed, verify: mixed}
     */
    private function settingsFor(array $environment): array
    {
        $result = Process::path(base_path())->env($environment + [
            'PUSHER_TIMEOUT' => false,
            'PUSHER_CONNECT_TIMEOUT' => false,
            'PUSHER_VERIFY_SSL' => false,
            'PUSHER_CA_BUNDLE' => false,
        ])->run([
            PHP_BINARY,
            '-r',
            // The file calls value(), env() and a helper class, and nothing else of the application, so it is not started.
            'require "vendor/autoload.php"; $c = (require "config/broadcasting.php")["connections"]["pusher"];'
            .' echo json_encode(["timeout" => $c["options"]["timeout"] ?? null, "connect_timeout" => $c["client_options"]["connect_timeout"] ?? null,'
            .' "verify" => $c["client_options"]["verify"] ?? "(not set)"]);',
        ]);

        $this->assertTrue($result->successful(), $result->errorOutput().$result->output());

        return json_decode($result->output(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array{array<string, string>, int, int}> */
    public static function limits(): array
    {
        return [
            'not set: 5 and 2 seconds' => [[], 5, 2],
            'set' => [['PUSHER_TIMEOUT' => '12', 'PUSHER_CONNECT_TIMEOUT' => '4'], 12, 4],
            // Empty is not 0: a line that is not filled in is the setting not being set (App\Support\Config\EnvNumber).
            'empty: the same as not set' => [['PUSHER_TIMEOUT' => '', 'PUSHER_CONNECT_TIMEOUT' => ''], 5, 2],
            'not a number: the same as not set' => [['PUSHER_TIMEOUT' => 'soon', 'PUSHER_CONNECT_TIMEOUT' => 'later'], 5, 2],
            '0 is no limit' => [['PUSHER_TIMEOUT' => '0', 'PUSHER_CONNECT_TIMEOUT' => '0'], 0, 0],
            'negative is no limit' => [['PUSHER_TIMEOUT' => '-3', 'PUSHER_CONNECT_TIMEOUT' => '-1'], 0, 0],
        ];
    }

    /** @param  array<string, string>  $environment */
    #[Test]
    #[DataProvider('limits')]
    public function the_limits_follow_the_settings(array $environment, int $timeout, int $connect): void
    {
        $settings = $this->settingsFor($environment);

        $this->assertSame($timeout, $settings['timeout']);
        $this->assertSame($connect, $settings['connect_timeout']);
    }

    /** @return array<string, array{array<string, string>, mixed}> */
    public static function certificateChecks(): array
    {
        return [
            'not set: left to the client, which checks' => [[], '(not set)'],
            'false: not checked' => [['PUSHER_VERIFY_SSL' => 'false'], false],
            'true: checked' => [['PUSHER_VERIFY_SSL' => 'true'], true],
            'a certificate authority file' => [['PUSHER_CA_BUNDLE' => 'C:/ca/cacert.pem'], 'C:/ca/cacert.pem'],
            'a certificate authority file wins over true' => [['PUSHER_VERIFY_SSL' => 'true', 'PUSHER_CA_BUNDLE' => 'C:/ca/cacert.pem'], 'C:/ca/cacert.pem'],
            'not a boolean: left to the client' => [['PUSHER_VERIFY_SSL' => 'perhaps'], '(not set)'],
        ];
    }

    /** @param  array<string, string>  $environment */
    #[Test]
    #[DataProvider('certificateChecks')]
    public function the_certificate_check_follows_the_settings(array $environment, mixed $verify): void
    {
        $this->assertSame($verify, $this->settingsFor($environment)['verify']);
    }

    #[Test]
    public function the_library_and_its_client_are_given_what_the_connection_says(): void
    {
        // What Laravel builds from a connection of the shape config/broadcasting.php gives: the limit on the whole call is an option of
        // the library, the limit on the connection and the certificate check are options of its HTTP client.
        $pusher = app(BroadcastManager::class)->pusher([
            'key' => 'phpunit-key',
            'secret' => 'phpunit-secret',
            'app_id' => 'phpunit-1',
            'options' => ['cluster' => 'mt1', 'useTLS' => true, 'timeout' => 9],
            'client_options' => ['connect_timeout' => 3, 'verify' => false],
        ]);
        $this->assertInstanceOf(Pusher::class, $pusher);

        $client = (new ReflectionProperty($pusher, 'client'))->getValue($pusher);
        // Guzzle 8 has no getConfig(): the settings are in a property.
        $guzzle = (new ReflectionProperty($client, 'config'))->getValue($client);

        $this->assertSame(9, $pusher->getSettings()['timeout'], 'The library is not given PUSHER_TIMEOUT.');
        $this->assertSame(3, $guzzle['connect_timeout'], 'The HTTP client is not given PUSHER_CONNECT_TIMEOUT.');
        $this->assertFalse($guzzle['verify'], 'PUSHER_VERIFY_SSL does not reach the HTTP client.');
    }

    #[Test]
    public function the_connection_has_its_client_options_where_laravel_reads_them(): void
    {
        $connection = config('broadcasting.connections.pusher');

        $this->assertArrayHasKey('connect_timeout', $connection['client_options'] ?? [], 'config/broadcasting.php: client_options belongs beside options, in the connection.');
        $this->assertArrayHasKey('timeout', $connection['options'], 'config/broadcasting.php: the limit on the call is a library option.');
        $this->assertArrayNotHasKey('client_options', $connection['options'], 'Inside options, the library ignores client_options.');
    }

    #[Test]
    public function a_pusher_that_never_answers_is_given_up_on_after_the_limit_in_the_environment(): void
    {
        $port = $this->silentServer();

        $started = microtime(true);
        $result = Process::path(base_path())->timeout(25)->env([
            'PUSHER_TIMEOUT' => '2',
            'PUSHER_CONNECT_TIMEOUT' => '2',
            // A server of this machine, which is the one place this process can reach; the credentials are made up.
            'PUSHER_APP_ID' => 'phpunit-1',
            'PUSHER_APP_KEY' => 'phpunit-key',
            'PUSHER_APP_SECRET' => 'phpunit-secret',
            'PUSHER_HOST' => '127.0.0.1',
            'PUSHER_PORT' => (string) $port,
            'PUSHER_SCHEME' => 'http',
            'PUSHER_FORCE_TLS' => 'false',
            'PUSHER_VERIFY_SSL' => '',
            'PUSHER_CA_BUNDLE' => '',
            // Nothing in this process may reach the database of the machine it runs on.
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'DB_URL' => '',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'APP_CONFIG_CACHE' => storage_path('framework/testing/no-config-cache.php'),
        ])->run([
            PHP_BINARY,
            '-r',
            'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();'
            .' try { app("Illuminate\Broadcasting\BroadcastManager")->connection("pusher")->broadcast(["forum.threads.1"], "ForumPostCreated", ["a" => 1]); echo "sent"; }'
            .' catch (Throwable $e) { echo get_class($e).": ".$e->getMessage(); }',
        ]);
        $took = microtime(true) - $started;

        $this->assertTrue($result->successful(), $result->errorOutput().$result->output());
        $this->assertStringStartsWith(BroadcastException::class.': ', trim($result->output()), 'The call should have failed with a broadcast error.');
        $this->assertGreaterThan(1.8, $took, 'It gave up before the limit.');
        $this->assertLessThan(15, $took, 'It waited much longer than the limit of 2 seconds.');
    }
}
