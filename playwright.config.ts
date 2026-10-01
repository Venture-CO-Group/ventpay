import { randomBytes } from 'node:crypto'
import { defineConfig, devices } from '@playwright/test'

// The browser tests (M5.1c-5; owner's decision of 2026-09-24).
//
// They run against their OWN database, `ventpay_e2e`, built by
// `php artisan ventpay:e2e-prepare` (see `make e2e`), through a real
// `artisan serve`. The session comes from the testing-only e2e login route,
// which exists only with APP_ENV=testing AND VENTPAY_E2E=true.
const port = 8765
const env = {
  APP_ENV: 'testing',
  VENTPAY_E2E: 'true',
  DB_DATABASE: 'ventpay_e2e',
  // The cookie has to stick on 127.0.0.1, whatever the dev .env says.
  SESSION_DOMAIN: '',
  SESSION_SECURE_COOKIE: 'false',
  // No Redis needed on the machine running the browser tests.
  SESSION_DRIVER: 'file',
  CACHE_STORE: 'file',
  QUEUE_CONNECTION: 'sync',
  // The admin refuses without a configured ventSSO; nothing is ever sent to
  // this one — the e2e login stands in for the sign-in.
  VENTSSO_ISSUER: 'https://sso.e2e.invalid',
  // Ten admin requests a minute per person is right for a person; a browser
  // run makes that many in seconds.
  VENTPAY_ADMIN_RATE_LIMIT: '10000',
  // The integration wizard (ADR 0003, owner decision 2026-10-01) — on ONLY
  // for this e2e run's own environment, never the application default
  // (CLAUDE.md §6). A throwaway signing secret, generated fresh per run the
  // same way `APP_KEY` below is (PR #99 review, NIT) rather than a fixed
  // string committed to the repo: long enough for `EndpointSecret`'s own
  // floor (32 chars; hex-encoding 32 random bytes is 64), and never an
  // outbound credential — the wizard e2e spec reveals a key but never dials
  // a real network address with it.
  WIZARD_ENABLED: 'true',
  VENTPAY_WEBHOOK_SIGNING_SECRET: randomBytes(32).toString('hex'),
  APP_URL: `http://127.0.0.1:${port}`,
  // APP_ENV=testing loads .env.testing, which has no key (phpunit.xml gives
  // the Pest suite its own). A throwaway key per run: nothing encrypted with
  // it outlives the run, and no secret is written anywhere.
  APP_KEY: `base64:${randomBytes(32).toString('base64')}`,
}

export default defineConfig({
  testDir: './tests/e2e',
  fullyParallel: false,
  workers: 1,
  forbidOnly: !!process.env.CI,
  retries: 0,
  reporter: [['list']],
  use: {
    baseURL: `http://127.0.0.1:${port}`,
    trace: 'retain-on-failure',
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
  webServer: {
    // --no-reload: otherwise `serve` clears non-passthrough variables from
    // the child's environment where variables_order includes E, and the server
    // would sit on .env.testing's database with the e2e switch off.
    command: `php artisan serve --no-reload --host=127.0.0.1 --port=${port}`,
    url: `http://127.0.0.1:${port}/up`,
    env,
    reuseExistingServer: false,
    timeout: 60_000,
  },
})
