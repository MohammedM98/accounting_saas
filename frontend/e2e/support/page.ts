/// <reference lib="dom" />
import { expect, type Page } from '@playwright/test';

// Helpers shared by the specs: fields by name, the page's language, the phone's width, the session,
// and the sidebar of S1-06 part 1 with its items.

/** A field by its accessible name. */
export function field(page: Page, name: string) {
  return page.getByRole('textbox', { name, exact: true });
}

/** `GET /api/v1/me` with the browser's session; the Referer makes the request stateful for Sanctum. */
export function me(page: Page) {
  return page.request.get('/api/v1/me', { headers: { Accept: 'application/json', Referer: page.url() } });
}

export async function expectArabicPage(page: Page) {
  await expect(page.locator('html')).toHaveAttribute('lang', 'ar');
  await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
}

/** No horizontal scroll (390 wide on the phone project). */
export async function expectNoHorizontalScroll(page: Page) {
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(overflow).toBeLessThanOrEqual(0);
}

/** The sidebar: on a phone it is the drawer, opened by the top bar's toggle. */
export async function sidebar(page: Page) {
  const toggle = page.getByRole('button', { name: 'فتح القائمة' });
  if (await toggle.isVisible()) await toggle.click();
  return page.getByRole('navigation', { name: 'القائمة الرئيسية' });
}

// The items of S1-06 part 1, section by section.
export const sales = ['فواتير المبيعات', 'مرتجعات المبيعات', 'العملاء'];
export const purchases = ['فواتير المشتريات', 'مرتجعات المشتريات', 'الموردون'];
export const cash = ['السندات', 'الشيكات', 'كشف حساب عميل أو مورد', 'أعمار الديون'];
export const reports = ['كل التقارير', 'ميزان المراجعة', 'قائمة الدخل', 'الميزانية العمومية', 'كشف حساب', 'تقرير الضريبة'];
export const accounting = ['القيود اليومية', 'دفتر الأستاذ', 'شجرة الحسابات', 'مراكز التكلفة', 'العملات وأسعار الصرف', 'السنوات المالية والفترات', 'الضرائب'];
export const allSections = ['المبيعات', 'المشتريات', 'النقد والشيكات', 'المحاسبة', 'التقارير', 'الإعدادات'];
