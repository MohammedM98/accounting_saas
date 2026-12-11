import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, post, register } from '../e2e/support/page';
import { shoot } from './shoot';

// S2-08 Cost centers against the real backend: the empty state of a new company, then centers made
// through the API of PK-05-P3-08 (two groups, their final centers, one switched off), the tree with a
// group open, the dialog under a group, the delete question, a search with its paths.
test.beforeAll(() => resetBackend());

async function centers(page: Page) {
  const make = async (code: string, name: string, is_group: boolean, parent_id: number | null = null) => {
    const answer = await post(page, '/api/v1/cost-centers', { parent_id, code, name, is_group });
    expect(answer.status()).toBe(201);
    return (await answer.json()).data.id as number;
  };
  const branches = await make('BR', 'الفروع', true);
  await make('BR-01', 'المعرض الرئيسي - رام الله', false, branches);
  await make('BR-02', 'المستودع', false, branches);
  const old = await make('BR-03', 'فرع نابلس القديم', false, branches);
  expect((await post(page, `/api/v1/cost-centers/${old}/deactivate`, {})).status()).toBe(200);
  const projects = await make('PR', 'المشاريع', true);
  await make('PR-01', 'مشروع تجهيز مدرسة البيرة', false, projects);
  await make('ADM', 'الإدارة العامة', false);
}

test('review: S2-08 cost centers', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));

  await page.goto('/cost-centers');
  await expect(page.getByRole('heading', { level: 1, name: 'مراكز التكلفة' })).toBeVisible();
  await expect(page.getByText('مراكز التكلفة اختيارية، وتفيد في التقارير حسب القسم أو المشروع')).toBeVisible();
  await shoot(page, info, 'empty');

  await centers(page);
  await page.goto('/cost-centers?filter[is_active]=');
  await expect(page.getByText('الفروع', { exact: true }).filter({ visible: true }).first()).toBeVisible();
  await page.getByRole('button', { name: 'فتح الفروع' }).filter({ visible: true }).first().click();
  await expect(page.getByText('فرع نابلس القديم').filter({ visible: true }).first()).toBeVisible();
  await shoot(page, info, 'tree');

  await page.getByRole('button', { name: /^إجراءات/ }).filter({ visible: true }).nth(1).click(); // BR, after ADM by code
  await page.getByRole('menuitem', { name: 'إضافة مركز فرعي' }).click();
  await expect(page.getByRole('dialog', { name: 'مركز تكلفة جديد' })).toBeVisible();
  await expect(page.getByRole('combobox', { name: /^المركز الأب/ })).toHaveValue('الفروع');
  await shoot(page, info, 'dialog');
  await page.keyboard.press('Escape');
  await expect(page.getByRole('dialog')).toHaveCount(0);

  await page.getByRole('button', { name: /^إجراءات/ }).filter({ visible: true }).last().click();
  await page.getByRole('menuitem', { name: 'حذف' }).click();
  await expect(page.getByRole('alertdialog')).toBeVisible();
  await shoot(page, info, 'delete');
  await page.keyboard.press('Escape');

  await page.goto('/cost-centers?filter[is_active]=1&search=%D9%85%D8%B4%D8%B1%D9%88%D8%B9');
  await expect(page.getByText('مشروع تجهيز مدرسة البيرة').filter({ visible: true }).first()).toBeVisible();
  await shoot(page, info, 'search');
});
