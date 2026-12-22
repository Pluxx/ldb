// Browser (E2E) tests for LDB. See TESTING.md ("Browser tests").
//   npm run test:e2e                          desktop + mobile (Chromium) against DDEV (https://ldb.ddev.site)
//   npm run test:e2e -- --project=desktop     one project
//   LDB_E2E_BASE_URL=http://localhost:8080 LDB_E2E_SQLITE_DIR=/var/www/data npm run test:e2e   docker compose stack
//   LDB_E2E_FIREFOX=1 npm run test:e2e -- --project=firefox                               optional Firefox run (WebKit: LDB_E2E_WEBKIT=1, --project=webkit)
//   npm run test:e2e -- --grep-invert @slow    skip the slower tests
import { defineConfig, devices } from '@playwright/test';

const CI = !!process.env.CI;
const baseURL = (process.env.LDB_E2E_BASE_URL || 'https://ldb.ddev.site').replace(/\/+$/, '') + '/';

// Chromium only: Firefox has no clipboard-read/-write permissions (copy tests skip themselves there).
const clipboard = { permissions: ['clipboard-read', 'clipboard-write'] };

export default defineConfig({
  testDir: 'tests/e2e',
  testMatch: '**/*.spec.mjs',
  globalSetup: './tests/e2e/global-setup.mjs',
  outputDir: 'test-results/e2e',
  timeout: 45_000,
  expect: { timeout: 10_000 },
  fullyParallel: false, // the tests of one file share its test database and run in order
  forbidOnly: CI,
  retries: CI ? 1 : 0,
  workers: process.env.LDB_E2E_WORKERS ? Number(process.env.LDB_E2E_WORKERS) : (CI ? 2 : 4),
  reporter: CI
    ? [['list'], ['html', { open: 'never', outputFolder: 'playwright-report' }], ['github']]
    : [['list'], ['html', { open: 'never', outputFolder: 'playwright-report' }]],
  use: {
    baseURL,
    ignoreHTTPSErrors: true, // DDEV's mkcert certificate
    locale: 'en-US',
    timezoneId: 'UTC',
    colorScheme: 'light',
    actionTimeout: 10_000,
    navigationTimeout: 20_000,
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'off',
  },
  projects: [
    {
      name: 'desktop',
      use: { ...devices['Desktop Chrome'], viewport: { width: 1280, height: 800 }, ...clipboard },
    },
    {
      name: 'mobile',
      // Chromium with a phone viewport and touch (no WebKit needed).
      use: { ...devices['Desktop Chrome'], viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2, ...clipboard },
      grepInvert: /@desktop-only/,
    },
    {
      // Right-to-left smoke run (Arabic UI) of the tests tagged @rtl.
      name: 'rtl',
      use: { ...devices['Desktop Chrome'], viewport: { width: 1280, height: 800 }, locale: 'ar', ...clipboard },
      grep: /@rtl/,
    },
    ...(process.env.LDB_E2E_FIREFOX ? [{
      name: 'firefox',
      use: { ...devices['Desktop Firefox'], viewport: { width: 1280, height: 800 } },
    }] : []),
    // The engine of Safari. Needs system libraries; the Playwright Docker image has them.
    ...(process.env.LDB_E2E_WEBKIT ? [{
      name: 'webkit',
      use: { ...devices['Desktop Safari'], viewport: { width: 1280, height: 800 } },
    }] : []),
  ],
});
