import { expect, test } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, field, register, sidebar } from '../e2e/support/page';
import { shoot } from './shoot';

// PK-06-P6-04: the phone's drawer closes on a link of the path it is on ("العملاء" to "الموردون"). At 1280 the
// sidebar stands beside the page and the same steps give the same pages. The last state is a changed
// form left from the drawer: the drawer goes and the question (decision 93) has the focus.
test.beforeAll(() => resetBackend());

test('PK-06-P6-04 review: the drawer', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));
  const go = async (name: string) => (await sidebar(page)).getByRole('link', { name, exact: true }).click();

  await page.goto('/partners?kind=customer');
  await expect(page.getByText('لا يوجد عملاء بعد. أضف أول عميل لتصدر له فاتورة')).toBeVisible();
  await go('الموردون');
  await expect(page.getByText('لا يوجد موردون بعد. أضف أول مورد لتسجّل فاتورة مشترياته')).toBeVisible();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await shoot(page, info, 'suppliers-from-customers');

  await page.getByRole('link', { name: 'مورد جديد' }).first().click();
  await field(page, 'الاسم').fill('مطبعة الأمل');
  await go('العملاء');
  const ask = page.getByRole('alertdialog');
  await expect(ask).toBeVisible();
  // The question hides the rest of the page from roles, so the drawer is looked for among the hidden too.
  await expect(page.getByRole('dialog', { includeHidden: true })).toHaveCount(0);
  await expect(ask.locator(':focus')).toHaveCount(1);
  await shoot(page, info, 'leave-from-the-drawer');
  await ask.getByRole('button', { name: 'إلغاء' }).click();
  await expect(field(page, 'الاسم')).toHaveValue('مطبعة الأمل');
  // The focus is on the page again: on the link of the sidebar, or the title when the drawer took its link away.
  await expect(info.project.name.includes('390') ? page.getByRole('heading', { level: 1 }) : page.getByRole('link', { name: 'العملاء', exact: true })).toBeFocused();
});
