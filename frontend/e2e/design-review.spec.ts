/// <reference lib="dom" />
import { fileURLToPath } from 'node:url';
import { expect, test, type Page } from '@playwright/test';

// PK-00-P4-12: the screenshots shown to the owner for the design approval (plan B1, B3 step 5).
// Every dev page at the project's width (desktop 1440, phone 390), with the approved accent and
// typeface; then a small comparison set, the style guide, one list page and one document form,
// with each of the four accent × typeface pairs, so the choice can still be compared. Files go to
// frontend/test-results/design-review/ (not committed); docs/design-review/README.md says how they
// are compressed into that folder. UI-CHECK gives it a screen's route instead:
// SCREENSHOT_ROUTES=/users,/users/new shoots only those routes, as approved/<width>/<route>.png.
const OUT = fileURLToPath(new URL('../test-results/design-review', import.meta.url));

const ROUTES = process.env.SCREENSHOT_ROUTES?.split(',').map((route) => route.trim()).filter(Boolean);
const PAGES: [name: string, path: string][] = [
  ['style', '/dev/style'],
  ['ui', '/dev/ui'],
  ...['list', 'report', 'dashboard', 'form', 'document-form', 'document-view', 'tree', 'settings', 'auth'].map(
    (name): [string, string] => [`foundation-${name}`, `/dev/foundations/${name}`],
  ),
];
const FLOWS = ['f1', 'f2', 'f3', 'f4', 'f5', 'f6'];
const COMPARED: [name: string, path: string][] = [
  ['style', '/dev/style'],
  ['list', '/dev/foundations/list'],
  ['document-form', '/dev/foundations/document-form'],
];
const ACCENTS = { a: '#1a7569', b: '#2e589f' };
const FACES = { a: 'IBM Plex Sans Arabic', b: 'Noto Sans Arabic' };
// The approved choice (conventions C6): accent A ink teal, typeface A IBM Plex.
const CHOSEN = { accent: ACCENTS.a, face: FACES.a, loaded: true };

/**
 * The accent and the first face in force on an element, and whether that face's Arabic files, in
 * both weights, are loaded. `fonts.load` asks for them itself, so a face just switched on is waited
 * for rather than read before the browser has requested it.
 */
async function inForce(page: Page, selector: string) {
  return page.locator(selector).first().evaluate(async (element) => {
    const style = getComputedStyle(element);
    const face = style.fontFamily.split(',')[0].trim().replace(/['"]/g, '');
    const weights = await Promise.all(['400', '500'].map((weight) => document.fonts.load(`${weight} 16px "${face}"`, 'دفتر')));
    const loaded = weights.every((faces) => faces.length > 0 && faces.every((font) => font.status === 'loaded'));
    return { accent: style.getPropertyValue('--color-primary-base').trim().toLowerCase(), face, loaded };
  });
}

async function open(page: Page, path: string) {
  await page.goto(path);
  await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
  await expect(page.getByRole('heading', { level: 1 }).first()).toBeVisible();
}

async function shoot(page: Page, file: string) {
  // No sideways scroll of the page itself, at either width.
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(overflow, `${file} scrolls sideways`).toBeLessThanOrEqual(0);
  // A full-page capture leaves a sticky element where the screen ended: the forms' bottom bar would
  // cover the lines. Sticky elements are put back in the flow for the capture, where they sit at
  // the top of the page and at its end anyway; the next page is a fresh load.
  await page.evaluate(() => {
    for (const element of document.querySelectorAll<HTMLElement>('*')) {
      if (getComputedStyle(element).position === 'sticky') element.style.position = 'static';
    }
  });
  await page.screenshot({ path: `${OUT}/${file}.png`, fullPage: true, animations: 'disabled' });
}

test('takes the screenshots of every dev page at 1440 and 390 wide', async ({ page }) => {
  test.setTimeout(240_000);
  const width = page.viewportSize()?.width;
  expect([1440, 390]).toContain(width);

  if (ROUTES) {
    for (const route of ROUTES) {
      await open(page, route);
      await shoot(page, `approved/${width}/${route.replace(/^\//, '').replace(/[^\w-]+/g, '-') || 'home'}`);
    }
    return;
  }

  // Every flow step, read from each flow's own bar, so a new step is never missed.
  const steps: [string, string][] = [];
  for (const flow of FLOWS) {
    await open(page, `/dev/flows/${flow}`);
    const links = await page.locator('ol:has([aria-current="step"]) a').evaluateAll((items) => items.map((item) => item.getAttribute('href') ?? ''));
    expect(links.length, flow).toBeGreaterThan(0);
    // Numbered in the flow's order, so the files sort as the owner clicks through them.
    for (const [index, href] of links.entries()) steps.push([`flow-${flow}-${index + 1}-${href.split('/').pop()}`, href]);
  }

  for (const [name, path] of [...PAGES, ...steps]) {
    await open(page, path);
    expect(await inForce(page, 'body'), name).toEqual(CHOSEN);
    await shoot(page, `approved/${width}/${name}`);
  }

  for (const accent of ['a', 'b'] as const) {
    for (const face of ['a', 'b'] as const) {
      for (const [name, path] of COMPARED) {
        await open(page, path);
        await page.locator('html').evaluate((html, [a, f]) => {
          html.dataset.accent = a;
          html.dataset.typeface = f;
        }, [accent, face]);
        expect(await inForce(page, 'body'), `${name} ${accent}${face}`).toEqual({ accent: ACCENTS[accent], face: FACES[face], loaded: true });
        // The style guide's own samples keep their candidate whatever the page around them holds.
        if (name === 'style') {
          for (const sample of ['a', 'b'] as const) {
            expect(await inForce(page, `[data-accent="${sample}"]:not(html)`)).toMatchObject({ accent: ACCENTS[sample] });
            expect(await inForce(page, `[data-typeface="${sample}"]:not(html)`)).toMatchObject({ face: FACES[sample], loaded: true });
          }
        }
        await shoot(page, `compare/${width}/accent-${accent}-type-${face}-${name}`);
      }
    }
  }
});
