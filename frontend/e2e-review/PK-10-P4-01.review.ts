import { execFileSync } from 'node:child_process';
import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, register } from '../e2e/support/page';
import { shoot } from './shoot';

// PK-10-P4-01: S5-01 Subscription on the real backend. A new company is in its trial (the shell's
// trial banner and the page); the request dialog; a fourth request in a day refused (429); then the
// same company with its trial moved to the history and a paid month that has ended: read-only, with
// the shell's read-only banner. The subscription rows are changed in accounting_e2e directly, as the
// platform owner's screens (S5-06) are not built yet.
test.beforeAll(() => resetBackend());

const sql = (statement: string) => execFileSync('mysql', ['-uapp', '-papp', process.env.DB_DATABASE!, '-e', statement], { stdio: 'pipe' });

async function openPage(page: Page) {
  await page.goto('/subscription');
  await expect(page.getByRole('heading', { level: 1, name: 'الاشتراك' })).toBeVisible();
  await expect(page.getByRole('region', { name: 'الاشتراك الحالي' })).toBeVisible();
}

test('PK-10-P4-01 review: S5-01', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));

  await openPage(page);
  await shoot(page, info, 'trial');

  const request = page.getByRole('button', { name: 'طلب تجديد أو تغيير الباقة' }).filter({ visible: true }).first();
  await request.click();
  const dialog = page.getByRole('dialog', { name: 'طلب تجديد أو تغيير الباقة' });
  await expect(dialog).toBeVisible();
  await dialog.getByLabel('رسالة').fill('نرغب في الاشتراك السنوي بعد انتهاء التجربة');
  await shoot(page, info, 'request-dialog');

  // Three a day per company (SB-05); the fourth is refused and the dialog keeps what was chosen.
  for (let sent = 0; sent < 3; sent++) {
    await dialog.getByRole('button', { name: 'إرسال الطلب' }).click();
    await expect(page.getByText('وصل طلبك، وسنتواصل معك لإتمام الدفع').first()).toBeVisible();
    await expect(dialog).toHaveCount(0);
    await request.click();
  }
  await dialog.getByRole('button', { name: 'إرسال الطلب' }).click();
  await expect(dialog.getByRole('alert')).toBeVisible();
  await shoot(page, info, 'request-refused');
  await page.keyboard.press('Escape');

  // The trial becomes history; a paid month that ended yesterday is current: read-only (V-33).
  const tenant = '(SELECT MAX(id) FROM tenants)';
  sql(`UPDATE subscriptions SET is_current = 0 WHERE tenant_id = ${tenant};`);
  sql(
    `INSERT INTO subscriptions (tenant_id, plan_id, status, billing_cycle, starts_at, current_period_ends_at, is_current, created_at, updated_at)
     SELECT tenant_id, plan_id, 'expired', 'monthly', NOW() - INTERVAL 31 DAY, NOW() - INTERVAL 1 DAY, 1, NOW(), NOW()
     FROM subscriptions WHERE tenant_id = ${tenant} ORDER BY id DESC LIMIT 1;`,
  );
  await openPage(page);
  await expect(page.getByRole('status', { name: /للقراءة فقط/ })).toBeVisible();
  await shoot(page, info, 'expired');
});
