import { devices, type PlaywrightTestConfig } from '@playwright/test';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

export const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

interface Suite {
    /** The file in database/ the suite builds for itself and throws away. */
    database: string;
    seeder: string;
    port: number;
    /** The environment variable that points the suite at a site that is already running, instead of starting one. */
    baseUrlVariable: string;
    /** More for tests/e2e/serve.mjs to read (its `E2E_…` variables), for a suite that needs the site set up in a way the others do not. */
    env?: Record<string, string>;
}

/**
 * The one thing a browser of the suites can reach: this machine and the site under test. Every other name fails to resolve, so a page that
 * tries (a build made with a Pusher key in `.env` opens a WebSocket to Pusher's servers from every signed-in page) is told "not found" by
 * the browser, before anything is sent, and nothing leaves the machine from the browser either (docs/e2e-tests.md).
 */
export function onlyTheSite(baseURL: string): string {
    const hosts = new Set(['127.0.0.1', 'localhost', new URL(baseURL).hostname]);

    return `--host-resolver-rules=${['MAP * ~NOTFOUND', ...[...hosts].map((host) => `EXCLUDE ${host}`)].join(', ')}`;
}

/**
 * What the browser suites share: the address they test, the application started for them (tests/e2e/serve.mjs) and the browser.
 * `E2E_BROWSER_CHANNEL=chrome` runs the Chrome that is installed instead of the Chromium Playwright downloads.
 */
export function appFor(suite: Suite): Pick<PlaywrightTestConfig, 'projects' | 'webServer'> & { baseURL: string } {
    const given = process.env[suite.baseUrlVariable];
    const baseURL = given ?? `http://127.0.0.1:${suite.port}`;

    return {
        baseURL,
        projects: [
            {
                name: 'chromium',
                use: {
                    ...devices['Desktop Chrome'],
                    channel: process.env.E2E_BROWSER_CHANNEL || undefined,
                    launchOptions: { args: [onlyTheSite(baseURL)] },
                },
            },
        ],
        webServer:
            given === undefined
                ? {
                      command: 'node tests/e2e/serve.mjs',
                      cwd: root,
                      url: baseURL,
                      reuseExistingServer: false,
                      timeout: 180_000,
                      env: {
                          ...(process.env as Record<string, string>),
                          PHP_BIN: process.env.PHP_BIN ?? 'php',
                          E2E_DATABASE: suite.database,
                          E2E_SEEDER: suite.seeder,
                          E2E_PORT: String(suite.port),
                          ...suite.env,
                      },
                  }
                : undefined,
    };
}
