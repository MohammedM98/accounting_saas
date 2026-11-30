import { expect, test } from '@playwright/test';

// PK-00-P4-11: the six flows of plan B11 as clickable wireframes on /dev/flows/f1 … /f6. Each step is
// the screen code its page stands for, the step's name in the flow's bar (two steps can share a
// screen), and the action that leads to the next page; the last step has none. The bar marks the
// current page with aria-current="step".
type Step = [code: string, name: string, next: string | null];

const flows: Record<string, Step[]> = {
  f1: [
    ['S1-01', 'تسجيل الدخول', 'تسجيل الدخول'],
    ['S1-05', 'رمز التحقق', 'تحقق'],
    ['S4-01', 'لوحة التحكم', null],
  ],
  f2: [
    ['S1-02', 'تسجيل الشركة', 'إنشاء الشركة'],
    ['S1-12', 'إعدادات الشركة', 'الخطوة التالية: شجرة الحسابات'],
    ['S2-01', 'شجرة الحسابات', 'الخطوة التالية: السنة المالية'],
    ['S2-04', 'السنة المالية', 'الخطوة التالية: المستخدمون'],
    ['S1-08', 'المستخدمون', 'الخطوة التالية: استيراد الأرصدة الافتتاحية'],
    ['S5-02', 'الأرصدة الافتتاحية', null],
  ],
  f3: [
    ['S3-06', 'فاتورة مبيعات', 'اعتماد'],
    ['S3-09', 'الاعتماد والطباعة', 'تسجيل سند قبض'],
    ['S3-13', 'سند قبض', 'ترحيل'],
    ['S3-15', 'السند مرحَّلاً', 'شيك 30018845'],
    ['S3-17', 'الشيك في الصندوق', 'إيداع'],
    ['S3-17', 'إيداع الشيك', 'تحصيل'],
    ['S3-17', 'التحصيل', null],
  ],
  f4: [
    ['S3-08', 'فاتورة مشتريات', 'اعتماد'],
    ['S3-09', 'الاعتماد', 'تسجيل سند صرف'],
    ['S3-14', 'سند صرف', 'ترحيل'],
    ['S3-15', 'السند مرحَّلاً', null],
  ],
  f5: [
    ['S3-09', 'فتح الفاتورة', 'إنشاء مرتجع'],
    ['S3-11', 'نموذج المرتجع', 'اعتماد'],
    ['S3-09', 'المرتجع معتمداً', null],
  ],
  f6: [
    ['S2-06', 'قيد يومية', 'ترحيل'],
    ['S2-07', 'القيد مرحَّلاً', '1101 الصندوق الرئيسي'],
    ['S2-09', 'دفتر الأستاذ', 'ميزان المراجعة'],
    ['S4-03', 'ميزان المراجعة', 'إقفال الفترة'],
    ['S2-04', 'إقفال الفترة', null],
  ],
};

test('F1 to F6 can each be clicked from the first page to the last', async ({ page }) => {
  for (const [flow, steps] of Object.entries(flows)) {
    await page.goto(`/dev/flows/${flow}`);
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expect(page.locator('html')).toHaveAttribute('lang', 'ar');
    for (const [index, [code, name, next]] of steps.entries()) {
      const current = page.locator('[aria-current="step"]');
      await expect(current, `${flow} step ${index + 1}`).toContainText(code);
      await expect(current, `${flow} step ${index + 1}`).toContainText(name);
      await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
      // The page's own link, not the sidebar's item of the same name.
      if (next) await page.getByRole('main').getByRole('link', { name: next, exact: true }).click();
    }
  }

  // F3 ends in one of two ways: the deposited cheque is collected (above) or it bounces.
  await page.goto('/dev/flows/f3/cheque-deposited');
  await page.getByRole('main').getByRole('link', { name: 'ارتجاع', exact: true }).click();
  await expect(page.locator('[aria-current="step"]')).toContainText('S3-17');
  await expect(page.locator('[aria-current="step"]')).toContainText('أو الارتجاع');
  await expect(page.getByText('مرتجع', { exact: true })).toBeVisible();
});
