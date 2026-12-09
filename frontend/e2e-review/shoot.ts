/// <reference lib="dom" />
import { fileURLToPath } from 'node:url';
import type { Page, TestInfo } from '@playwright/test';
import { expectArabicPage, expectNoHorizontalScroll } from '../e2e/support/page';

const OUT = fileURLToPath(new URL('../test-results/review', import.meta.url));

/**
 * One screenshot, `<name>-<project>.png`, after the checks every screen owes: Arabic, right to left,
 * no sideways scroll. The dark projects put the `dark` class on <html> (hooks/use-theme.tsx: v1 has
 * no theme switch, so the class is set here, again after each navigation). Sticky elements go back in
 * the flow so a full-page capture does not leave a bar over the lines (as design-review.spec.ts does),
 * and are put back afterwards, so the next state on the same page keeps its layout. With a dialog
 * open the capture is the screen alone, as a person sees it: the page behind cannot scroll, and its
 * overlay is fixed to the screen, so a full page would show the rest of the page sharp below it (UX-FX-02).
 */
export async function shoot(page: Page, info: TestInfo, name: string) {
  const dark = info.project.use.colorScheme === 'dark';
  await page.evaluate((on) => document.documentElement.classList.toggle('dark', on), dark);
  await expectArabicPage(page);
  await expectNoHorizontalScroll(page);
  const file = `${OUT}/${process.env.REVIEW_STEP}/${name}-${info.project.name}.png`;
  if (await page.locator('[role=dialog], [role=alertdialog]').filter({ visible: true }).count()) {
    await page.screenshot({ path: file, animations: 'disabled' });
    return;
  }
  await page.evaluate(() => {
    for (const element of document.querySelectorAll<HTMLElement>('*')) {
      if (getComputedStyle(element).position === 'sticky') {
        element.dataset.reviewSticky = element.style.position;
        element.style.position = 'static';
      }
    }
  });
  await page.screenshot({ path: file, fullPage: true, animations: 'disabled' });
  await page.evaluate(() => {
    for (const element of document.querySelectorAll<HTMLElement>('[data-review-sticky]')) {
      element.style.position = element.dataset.reviewSticky ?? '';
      delete element.dataset.reviewSticky;
    }
  });
}
