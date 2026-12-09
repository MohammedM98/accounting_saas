import { expect, test } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, register } from '../e2e/support/page';
import { shoot } from './shoot';

// The pattern for a step's own <step code>.review.ts, on two screens that exist (S2-01, S2-03):
// `scripts/review-shots.sh example` with REVIEW_OUT set to a scratch folder tries the harness.
// A step's file registers, opens its screen, and shoots each state its screen part names. Keep the
// beforeAll: it empties the database and the cache once per run, so the sign-up limit (five an hour
// from one address, SB-05) is not reached by the four runs of several tests.
test.beforeAll(() => resetBackend());

test('example review: S2-01 and S2-03', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));

  await page.goto('/accounts');
  await expect(page.getByRole('heading', { level: 1, name: 'شجرة الحسابات' })).toBeVisible();
  // Wait for the data itself, or the shot shows the loading skeleton.
  await expect(page.getByText('الأصول', { exact: true }).filter({ visible: true }).first()).toBeVisible();
  await shoot(page, info, 'accounts');

  await page.goto('/currencies');
  await expect(page.getByRole('heading', { level: 1, name: 'العملات وأسعار الصرف' })).toBeVisible();
  await expect(page.getByText('USD', { exact: true }).filter({ visible: true }).first()).toBeVisible();
  await shoot(page, info, 'currencies');
});
