/// <reference lib="dom" />
import { expect, test, type Page } from '@playwright/test';

// PK-00-P4-19: PrintLayout is the A4 frame of every printed document (ui-prompts 1.5, Print). The
// dev page `/dev/components?print=one` (or `three`) shows the frame alone, as a document's print
// route will; the PDF Chromium makes from it is the printed sheet.

// A4 in PDF points (1 mm = 72 / 25.4 pt), and the PDF's own rounding.
const A4 = { width: (210 * 72) / 25.4, height: (297 * 72) / 25.4 };

async function printed(page: Page, example: 'one' | 'three') {
  await page.goto(`/dev/components?print=${example}`);
  await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
  await expect(page.locator('[data-print-sheet]')).toBeVisible();
  // The company header comes from the mocked settings, and the logo from its endpoint.
  await expect.poll(() => page.locator('[data-print-sheet] img').evaluate((img: HTMLImageElement) => img.naturalWidth)).toBeGreaterThan(0);
  // A dialog or menu open when printing sits outside #root, as Radix's portals do.
  await page.evaluate(() => {
    const portal = document.createElement('div');
    portal.dataset.testPortal = '';
    portal.textContent = 'dialog';
    document.body.append(portal);
  });
  await page.emulateMedia({ media: 'print' });
  const pdf = (await page.pdf({ preferCSSPageSize: true, printBackground: true })).toString('latin1');
  const boxes = [...pdf.matchAll(/\/MediaBox\s*\[\s*0\s+0\s+([\d.]+)\s+([\d.]+)\s*\]/g)].map((m) => ({ width: Number(m[1]), height: Number(m[2]) }));
  return { pages: boxes, sheet: page.locator('[data-print-sheet]') };
}

test('the print layout fits A4 right to left', async ({ page }) => {
  for (const [example, count] of [['one', 1], ['three', 3]] as const) {
    const { pages, sheet } = await printed(page, example);

    // A4, portrait, and as many pages as the body needs.
    expect(pages, `${example}: pages`).toHaveLength(count);
    for (const box of pages) {
      expect(Math.abs(box.width - A4.width)).toBeLessThan(1.5);
      expect(Math.abs(box.height - A4.height)).toBeLessThan(1.5);
    }

    // Right to left: the sheet reads from the right, its title on the right edge.
    await expect(sheet).toHaveAttribute('dir', 'rtl');
    const title = await sheet.locator('h1').evaluate((h) => {
      const box = h.getBoundingClientRect();
      const page = h.closest('[data-print-sheet]')!.getBoundingClientRect();
      return { direction: getComputedStyle(h).direction, toRight: page.right - box.right, toLeft: box.left - page.left };
    });
    expect(title.direction).toBe('rtl');
    expect(title.toRight).toBeLessThan(title.toLeft);

    // Nothing wider than the printable width of the page (210 mm less the two 14 mm margins).
    const viewport = page.viewportSize()!;
    await page.setViewportSize({ width: Math.floor(((210 - 28) * 96) / 25.4), height: viewport.height });
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    await page.setViewportSize(viewport);
    expect(overflow, `${example}: wider than the page`).toBeLessThanOrEqual(0);

    // print.css is in force: the sheet prints alone, from the top of the page.
    const alone = await page.evaluate(() => ({
      portal: getComputedStyle(document.querySelector('[data-test-portal]')!).display,
      around: getComputedStyle(document.querySelector('main')!).paddingTop,
    }));
    expect(alone).toEqual({ portal: 'none', around: '0px' });

    // The table header repeats on every page, the totals never split from the last line, and nothing
    // that acts is printed.
    const rules = await sheet.evaluate((element) => {
      const head = element.querySelector('thead');
      const totals = element.querySelector('[data-print="totals"]');
      return {
        head: head ? getComputedStyle(head).display : null,
        totalsInside: totals ? getComputedStyle(totals).breakInside : null,
        totalsBefore: totals ? getComputedStyle(totals).breakBefore : null,
        buttons: element.querySelectorAll('button, a[href]').length,
      };
    });
    expect(rules).toEqual({ head: 'table-header-group', totalsInside: 'avoid', totalsBefore: 'avoid', buttons: 0 });
    await page.emulateMedia({ media: 'screen' });
  }
});
