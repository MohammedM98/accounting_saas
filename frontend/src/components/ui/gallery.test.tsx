import { render, screen } from '@testing-library/react';
import { ESLint } from 'eslint';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createMemoryRouter } from 'react-router';
import { App } from '@/app/App';
import { routes } from '@/app/router';
import * as Pagination from './pagination';

// Every base component file of src/components/ui (one AlignUI component each).
const componentFiles = Object.keys(import.meta.glob('./*.tsx'))
  .map((path) => path.slice(2, -'.tsx'.length))
  .filter((name) => !name.endsWith('.test'))
  .sort();

describe('the AlignUI base components', () => {
  let warnings: unknown[][];

  beforeEach(() => {
    warnings = [];
    for (const level of ['error', 'warn'] as const) {
      vi.spyOn(console, level).mockImplementation((...args: unknown[]) => void warnings.push([level, ...args]));
    }
  });
  afterEach(() => vi.restoreAllMocks());

  it('renders every base component without an error and without a console warning', async () => {
    render(<App router={createMemoryRouter(routes, { initialEntries: ['/dev/ui'] })} />);

    const shown = (await screen.findAllByTestId(/^ui-/, {}, { timeout: 10000 }))
      .map((section) => section.dataset.testid?.slice('ui-'.length))
      .sort();
    expect(componentFiles.length).toBeGreaterThan(50);
    expect(shown).toEqual(componentFiles);
    expect(warnings).toEqual([]);
  });

  it('no base component uses a physical left or right class', async () => {
    const eslint = new ESLint({ cwd: process.cwd() });
    const results = await eslint.lintFiles(['src/components/ui', 'src/utils', 'src/hooks']);
    const physical = results.flatMap((r) =>
      r.messages
        .filter((m) => m.ruleId === 'project/no-physical-direction-class')
        .map((m) => `${r.filePath.slice(process.cwd().length)}:${m.line} ${m.message}`),
    );
    expect(physical).toEqual([]);
  });

  it('the current page of the pager is a solid accent square (R1 region 6)', () => {
    render(
      <Pagination.Root>
        <Pagination.Item>1</Pagination.Item>
        <Pagination.Item current aria-current='page'>
          2
        </Pagination.Item>
      </Pagination.Root>,
    );
    const current = screen.getByRole('button', { name: '2' });
    expect(current.className).toMatch(/(^|\s)bg-primary-base(\s|$)/);
    expect(current.className).toMatch(/(^|\s)text-static-white(\s|$)/);
    expect(screen.getByRole('button', { name: '1' }).className).not.toMatch(/bg-primary-base/);
  });
});
