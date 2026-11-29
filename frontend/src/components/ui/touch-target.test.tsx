// PK-00-P4-04: below the md breakpoint every small control has a hit area of 44 x 44 px (C6).
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { render, screen } from '@testing-library/react';
import { createMemoryRouter } from 'react-router';
import { describe, expect, it } from 'vitest';
import { App } from '@/app/App';
import { routes } from '@/app/router';

// What a person taps: buttons, links, checkboxes, radios, switches, tabs, options.
const CONTROLS =
  'button, a[href], [role=checkbox], [role=radio], [role=switch], [role=tab], [role=option], [role=menuitem]';

describe('touch targets', () => {
  it('the touch-target utility extends the hit area to 44 px below md, without changing the look', () => {
    const css = readFileSync(join(__dirname, '../../styles/index.css'), 'utf8');
    const rule = css.slice(css.indexOf('@utility touch-target'));
    expect(rule).toMatch(/@media \(width < 48rem\)/);
    expect(rule).toMatch(/min-width: 44px/);
    expect(rule).toMatch(/min-height: 44px/);
    expect(rule).toMatch(/content: ''/);
  });

  it('every small control gets a 44 px hit area below md', async () => {
    render(<App router={createMemoryRouter(routes, { initialEntries: ['/dev/ui'] })} />);
    await screen.findAllByTestId(/^ui-/, {}, { timeout: 10000 });

    const missing = [...document.querySelectorAll<HTMLElement>(CONTROLS)]
      // Left out, each with its reason (CHANGES.md, item 5): the fancy button keeps both pseudo-elements
      // for its sheen and screens do not use it (UI-2 refuses gradients); the dots of the dot stepper
      // and a tag's dismiss button sit closer than 44 px to their neighbours, so an extension would
      // take the taps meant for the next dot or for the tag's label.
      .filter((el) => !el.closest('[data-testid="ui-fancy-button"], [data-testid="ui-dot-stepper"]'))
      .filter((el) => !el.closest('[data-testid="ui-tag"]'))
      .filter((el) => !el.classList.contains('touch-target'))
      .map((el) => `${el.closest<HTMLElement>('[data-testid^="ui-"]')?.dataset.testid}: <${el.tagName.toLowerCase()} class="${el.className.slice(0, 50)}">`);
    expect([...new Set(missing)]).toEqual([]);
  });

  it('each control with a touch target is the containing block of its extension', async () => {
    render(<App router={createMemoryRouter(routes, { initialEntries: ['/dev/ui'] })} />);
    await screen.findAllByTestId(/^ui-/, {}, { timeout: 10000 });
    const unpositioned = [...document.querySelectorAll<HTMLElement>('.touch-target')]
      .filter((el) => !['relative', 'absolute', 'fixed', 'sticky'].some((p) => el.classList.contains(p)))
      .map((el) => el.closest<HTMLElement>('[data-testid^="ui-"]')?.dataset.testid);
    expect([...new Set(unpositioned)]).toEqual([]);
  });
});
