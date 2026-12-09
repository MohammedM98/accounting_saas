import { expect, test } from '@playwright/test';
import { emailOf, register } from '../e2e/support/page';
import { shoot } from './shoot';

// The pattern for a step's own <step code>.review.ts, on two screens that exist (S2-01, S2-03):
// `scripts/review-shots.sh example` with REVIEW_OUT set to a scratch folder tries the harness.
// A step's file registers, opens its screen, and shoots each state its screen part names.
test('example review: S2-01 and S2-03', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));

  await page.goto('/accounts');
  await expect(page.getByRole('heading', { level: 1, name: 'شجرة الحسابات' })).toBeVisible();
  await shoot(page, info, 'accounts');

  await page.goto('/currencies');
  await expect(page.getByRole('heading', { level: 1 }).first()).toBeVisible();
  await shoot(page, info, 'currencies');
});
