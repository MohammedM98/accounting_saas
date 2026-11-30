import { execFileSync } from 'node:child_process';
import { mkdtempSync, readdirSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, relative } from 'node:path';
import { afterAll, beforeAll, describe, expect, it } from 'vitest';

// Conventions C6 and SB-12: the dev pages and the mocked API (MSW) are only in a build with
// VITE_SHOW_DEV_PAGES=1 (the production-like stack, staging). A production build, the real
// `vite build` with the flag unset, holds no /dev/ route, no MSW code and no worker file. The build
// with the flag is built too, so each marker below is shown to find what it looks for.

const MARKERS: Record<string, RegExp> = {
  'a /dev/ route': /[`'"]\/dev\//,
  'MSW code': /\[MSW\]|__MSW_|x-msw-intention|virtual:msw|mockServiceWorker/,
};

type Build = { dir: string; files: string[] };

function build(showDevPages: boolean): Build {
  const dir = mkdtempSync(join(tmpdir(), 'build-'));
  // The environment of `npm run build`: none of Vitest's own (its NODE_ENV=test makes a dev build).
  const env = Object.fromEntries(
    Object.entries(process.env).filter(([key]) => key !== 'NODE_ENV' && key !== 'MODE' && !/^VITE/.test(key)),
  );
  if (showDevPages) env.VITE_SHOW_DEV_PAGES = '1';
  execFileSync('npx', ['vite', 'build', '--outDir', dir, '--emptyOutDir', '--logLevel', 'error'], { env, stdio: 'pipe' });
  const files = readdirSync(dir, { recursive: true, withFileTypes: true })
    .filter((entry) => entry.isFile())
    .map((entry) => relative(dir, join(entry.parentPath, entry.name)));
  return { dir, files };
}

/** "file: marker" for every text file of the build that a marker finds, and the worker file itself. */
function findings({ dir, files }: Build): string[] {
  const found = files.filter((file) => file.endsWith('mockServiceWorker.js')).map((file) => `${file}: the MSW worker`);
  for (const file of files.filter((name) => /\.(js|css|html)$/.test(name))) {
    const text = readFileSync(join(dir, file), 'utf8');
    for (const [what, marker] of Object.entries(MARKERS)) {
      if (marker.test(text)) found.push(`${file}: ${what}`);
    }
  }
  return found.sort();
}

let production: Build;
let withDevPages: Build;

beforeAll(() => {
  production = build(false);
  withDevPages = build(true);
}, 120_000);

afterAll(() => {
  for (const b of [production, withDevPages]) if (b) rmSync(b.dir, { recursive: true, force: true });
});

describe('the production build', () => {
  it('a production build has no /dev route and no MSW code', () => {
    expect(findings(production)).toEqual([]);
  });

  it('the build with the dev pages holds each marker, so the check finds them', () => {
    const found = findings(withDevPages).join('\n');
    expect(found).toContain('mockServiceWorker.js: the MSW worker');
    for (const what of Object.keys(MARKERS)) expect(found).toContain(`: ${what}`);
  });

  it('SB-10 index.html has no inline script or style, which the policy would refuse', () => {
    const html = readFileSync(join(production.dir, 'index.html'), 'utf8');
    expect(html.match(/<script(?![^>]*\ssrc=)[^>]*>/g) ?? []).toEqual([]);
    expect(html.match(/<style[\s>]|\sstyle=/g) ?? []).toEqual([]);
    expect(html).toContain('<script type="module" crossorigin src="/assets/');
  });
});
