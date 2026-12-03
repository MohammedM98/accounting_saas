import { defineConfig, devices } from '@playwright/test';

// docs/tests.md section 8: two projects, desktop and phone, both Chromium, in Arabic and the
// company's time zone; every spec runs in both. The web server is the built frontend; the build
// carries the dev pages (VITE_SHOW_DEV_PAGES=1) so the wireframes of PK-00-P4-11 can be opened, and
// goes to dist-e2e/ so the production build in dist/ never holds them.
export default defineConfig({
  testDir: './e2e',
  // The owner's screenshots are not a gate (docs/tests.md section 8).
  testIgnore: process.env.CI ? ['design-review.spec.ts'] : [],
  forbidOnly: Boolean(process.env.CI),
  // One spec at a time: they share the one database that e2e/support/backend.ts empties.
  workers: 1,
  reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
  use: {
    baseURL: 'http://127.0.0.1:4173',
    locale: 'ar',
    timezoneId: 'Asia/Hebron',
    trace: 'off',
  },
  projects: [
    { name: 'desktop', use: { ...devices['Desktop Chrome'], viewport: { width: 1440, height: 900 } } },
    { name: 'phone', use: { ...devices['Desktop Chrome'], viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true } },
  ],
  webServer: {
    command: 'npx vite build --outDir dist-e2e && npx vite preview --outDir dist-e2e --host 127.0.0.1 --port 4173 --strictPort',
    url: 'http://127.0.0.1:4173',
    env: { VITE_SHOW_DEV_PAGES: '1' },
    // Never a server already on the port: it may be a build without the dev pages.
    reuseExistingServer: false,
    timeout: 180_000,
  },
});
