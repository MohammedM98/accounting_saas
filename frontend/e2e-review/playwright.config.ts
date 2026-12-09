import { fileURLToPath } from 'node:url';
import { defineConfig, devices } from '@playwright/test';
import base from '../playwright.config';

// The review screenshots of one screen step (scripts/review-shots.sh), never run by CI or check.sh:
// CI's `npx playwright test` reads ../playwright.config.ts, whose test folder is e2e/. Four projects,
// 1280 and 390 wide, light and dark; the step's file is <step code>.review.ts in this folder.
const FRONTEND = fileURLToPath(new URL('..', import.meta.url));
const desktop = { ...devices['Desktop Chrome'], viewport: { width: 1280, height: 800 } };
const phone = { ...devices['Desktop Chrome'], viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true };

export default defineConfig({
  ...base,
  testDir: '.',
  testMatch: `${process.env.REVIEW_STEP ?? ''}.review.ts`,
  testIgnore: [],
  outputDir: `${FRONTEND}test-results/review-run`,
  reporter: 'list',
  projects: [
    { name: '1280', use: { ...desktop, colorScheme: 'light' } },
    { name: '1280-dark', use: { ...desktop, colorScheme: 'dark' } },
    { name: '390', use: { ...phone, colorScheme: 'light' } },
    { name: '390-dark', use: { ...phone, colorScheme: 'dark' } },
  ],
  // The same preview build as the e2e specs, run from frontend/ rather than from this folder.
  webServer: { ...(base.webServer as Exclude<typeof base.webServer, unknown[] | undefined>), cwd: FRONTEND },
});
