import { execFileSync, spawn } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

// Starts the application for a browser suite (docs/e2e-tests.md): a database of its own, built from a seeder, and the built-in PHP server.
// The Playwright configs start this through tests/e2e/server.ts and say which database, seeder and port to use.

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const php = process.env.PHP_BIN ?? 'php';
const port = process.env.E2E_PORT ?? '8000';
const databaseName = process.env.E2E_DATABASE ?? '';
const seeder = process.env.E2E_SEEDER ?? '';

function refuse(message) {
    console.error(message);
    process.exit(1);
}

// The database is rebuilt from nothing on every start, so it can only be a file made for this: never the one in .env.
if (!/^[a-z0-9-]+\.sqlite$/.test(databaseName) || !/^[A-Za-z]+Seeder$/.test(seeder)) {
    refuse('E2E_DATABASE must be the name of a .sqlite file in database/ and E2E_SEEDER the name of a seeder.');
}

// While Vite's dev server runs, the pages ask it for their scripts, which a test browser cannot use.
if (fs.existsSync(path.join(root, 'public/hot'))) {
    refuse('public/hot exists, so the pages would load from a Vite dev server. Stop it, or remove public/hot, and run again.');
}

if (!fs.existsSync(path.join(root, 'public/build/manifest.json'))) {
    refuse('There is no build in public/build. Run `npm run build` first.');
}

const database = path.join(root, 'database', databaseName);

// What phpunit.xml blanks so that no test reaches a real service is blank here too: the credentials of Pusher, Stripe, Discord, Tebex
// and the rest, whatever .env holds. A new service is added there, once.
const testSettings = fs.readFileSync(path.join(root, 'phpunit.xml'), 'utf8');
const blanked = testSettings.matchAll(/<env name="([A-Z0-9_]+)" value="" force="true"\/>/g);
const blank = Object.fromEntries(Array.from(blanked, ([, name]) => [name, '']));

// An empty list would hand every one of them from .env to the server without a word.
if (!['PUSHER_APP_SECRET', 'STRIPE_SECRET', 'DISCORD_WEBHOOK_URL', 'TEBEX_PRIVATE_KEY'].every((name) => name in blank)) {
    refuse('phpunit.xml no longer lists the settings to blank in the form this script reads.');
}

// Everything the application would otherwise take from .env that reaches outside this machine, or this database, is set here.
const env = {
    ...process.env,
    ...blank,
    APP_URL: `http://127.0.0.1:${port}`,
    APP_FORCE_HTTPS: 'false',
    DB_CONNECTION: 'sqlite',
    DB_DATABASE: database,
    DB_URL: '',
    // The server is http://127.0.0.1: a session cookie pinned to the site's own domain (SESSION_DOMAIN in .env) is never stored for that
    // host, so a cart added in one request would be missing from the next.
    SESSION_DOMAIN: 'null',
    SESSION_SECURE_COOKIE: 'false',
    // Every test signs in from this one address, more than 20 times in a minute: the per-place sign-in limit is not what the suite tests.
    SIGN_IN_RATE_LIMIT: '1000',
    // The API takes a request from these hosts for the site itself and lets the session answer it. The suite's own address has to be
    // one, whatever .env lists.
    SANCTUM_STATEFUL_DOMAINS: `127.0.0.1:${port}`,
    SESSION_DRIVER: 'database',
    CACHE_STORE: 'database',
    QUEUE_CONNECTION: 'database',
    MAIL_MAILER: 'array',
    BROADCAST_CONNECTION: 'log',
    BROADCAST_FORCE_LOG: 'true',
    FILESYSTEM_DISK: 'local',
    LOG_CHANNEL: 'stack',
    LOG_STACK: 'single',
    // No sign-in provider is set up, whatever .env has: a site with the credentials of a real Google or Discord application would offer
    // the buttons, and the test of "none set, none offered" would depend on whose machine it ran on.
    GOOGLE_CLIENT_ID: '',
    GOOGLE_CLIENT_SECRET: '',
    DISCORD_CLIENT_ID: '',
    DISCORD_CLIENT_SECRET: '',
    STEAM_API_KEY: '',
    // No Discord server and no bot, whatever .env has: the role mappings page asks the site for the roles of the server only when both are
    // set, and the site would then ask Discord (with this token). A suite that needs the page to ask says so in tests/e2e/playwright.config.ts,
    // gives made-up values, and answers the request itself; the others never reach Discord, and the console of a page stays empty.
    DISCORD_GUILD_ID: process.env.E2E_DISCORD_GUILD_ID ?? '',
    DISCORD_BOT_TOKEN: process.env.E2E_DISCORD_BOT_TOKEN ?? '',
    SEARCH_DRIVER: 'database',
    // A cached configuration (`php artisan config:cache`) is read instead of .env and of everything set above, so `migrate:fresh` would
    // run against whatever database it names. These files never exist: the application reads its configuration, routes and events from
    // the source, the way a new checkout does.
    APP_CONFIG_CACHE: 'test-results/e2e-no-config-cache.php',
    APP_ROUTES_CACHE: 'test-results/e2e-no-routes-cache.php',
    APP_EVENTS_CACHE: 'test-results/e2e-no-events-cache.php',
};

for (const suffix of ['', '-wal', '-shm']) {
    fs.rmSync(database + suffix, { force: true });
}

fs.closeSync(fs.openSync(database, 'a'));

const resolved = (file) => (process.platform === 'win32' ? path.resolve(file).toLowerCase() : path.resolve(file));

// Whatever else could change which database the application uses, `migrate:fresh` is only run once Laravel itself says it is this file.
function usesTheDatabase() {
    try {
        const used = JSON.parse(execFileSync(php, ['artisan', 'db:show', '--json'], { cwd: root, env, encoding: 'utf8' })).platform.config;

        return used.driver === 'sqlite' && resolved(String(used.database)) === resolved(database);
    } catch {
        return false;
    }
}

if (!usesTheDatabase()) {
    refuse(`The application would not use ${database}, so the database is not rebuilt. Look for what overrides the settings (a cached configuration, an environment file).`);
}

execFileSync(php, ['artisan', 'migrate:fresh', '--force', `--seeder=${seeder}`], { cwd: root, stdio: 'inherit', env });

// artisan serve keeps the database settings from reaching the pages, so the built-in server is started directly and inherits this process.
// It writes a line to the error output for every request, which is a file here, with whatever the application reports.
const server = path.join(root, 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php');
fs.mkdirSync(path.join(root, 'test-results'), { recursive: true });
const log = fs.openSync(path.join(root, 'test-results', `server-${databaseName.replace(/\.sqlite$/, '')}.log`), 'w');
// PHP's own limits on what a request may carry are set here, not left to whatever php.ini the machine has (Herd 2M and 2M, a default
// install 2M and 8M, a server in production a good deal more): a test of what a page does with a refused upload has to refuse the same
// size everywhere.
const child = spawn(php, ['-d', 'upload_max_filesize=2M', '-d', 'post_max_size=2M', '-S', `127.0.0.1:${port}`, server], {
    cwd: path.join(root, 'public'),
    stdio: ['ignore', log, log],
    env,
});

child.on('exit', (code) => {
    process.exit(code ?? 1);
});
