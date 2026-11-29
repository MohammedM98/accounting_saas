// PK-00-P4-04: the design tokens hold the contrast, colour and Arabic type rules of UI-2.
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { describe, expect, it } from 'vitest';

const SRC = join(__dirname, '..');
const tokensCss = readFileSync(join(__dirname, 'tokens.css'), 'utf8');

// --- the custom properties of each scope of tokens.css ---------------------------------------
type Vars = Record<string, string>;
function block(selector: string): Vars {
  const start = tokensCss.indexOf(`${selector} {`);
  if (start < 0) throw new Error(`tokens.css has no ${selector} block`);
  const body = tokensCss.slice(start, tokensCss.indexOf('\n}', start));
  const vars: Vars = {};
  for (const m of body.replace(/\/\*[\s\S]*?\*\//g, '').matchAll(/(--[\w-]+)\s*:\s*([^;]+);/g)) {
    vars[m[1]!] = m[2]!.trim();
  }
  return vars;
}
const LIGHT = block('@theme');
const DARK = block('.dark');
const ACCENT_B = block("[data-accent='b']");

function resolve(name: string, scopes: Vars[], depth = 0): string {
  if (depth > 20) throw new Error(`loop at ${name}`);
  const value = scopes.reduceRight<string | undefined>((found, s) => found ?? s[name], undefined);
  if (value === undefined) throw new Error(`${name} is not defined`);
  const ref = /^var\((--[\w-]+)\)$/.exec(value)?.[1];
  return ref ? resolve(ref, scopes, depth + 1) : value;
}

// --- colour maths (WCAG 2) --------------------------------------------------------------------
type Rgba = [number, number, number, number];
function parse(hex: string): Rgba {
  const h = /^#([0-9a-f]{3,8})$/i.exec(hex)?.[1];
  if (!h || ![3, 6, 8].includes(h.length)) throw new Error(`not a hex colour: ${hex}`);
  const full = h.length === 3 ? [...h].map((c) => c + c).join('') : h;
  const n = (i: number) => parseInt(full.slice(i, i + 2), 16) / 255;
  return [n(0), n(2), n(4), full.length === 8 ? n(6) : 1];
}
const over = ([r, g, b, a]: Rgba, [br, bg, bb]: Rgba): Rgba => [
  r * a + br * (1 - a),
  g * a + bg * (1 - a),
  b * a + bb * (1 - a),
  1,
];
const lum = ([r, g, b]: Rgba) => {
  const c = (v: number) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4);
  return 0.2126 * c(r) + 0.7152 * c(g) + 0.0722 * c(b);
};
function contrast(fg: string, bg: string, ground: string): number {
  const back = over(parse(bg), parse(ground));
  const [a, b] = [lum(over(parse(fg), back)), lum(back)];
  return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
}

// --- the pairs the program draws --------------------------------------------------------------
const SURFACES = ['bg-white-0', 'bg-weak-50', 'bg-ground'];
const MEANINGS = ['error', 'warning', 'success', 'information', 'locked'];
type Pair = [fg: string, bg: string, min: number];
function pairs(dark: boolean): Pair[] {
  // On the dark surfaces a colour light enough for text cannot also carry a white label at 4.5:
  // in dark the white label on a filled accent or state colour is held to 3 (the program ships
  // light only, decision 19; the dark theme is kept ready).
  const onFill = dark ? 3 : 4.5;
  const list: Pair[] = [];
  for (const s of SURFACES) {
    for (const t of ['text-strong-950', 'text-sub-600', 'text-soft-400', 'primary-base']) list.push([t, s, 4.5]);
    for (const m of MEANINGS) list.push([`${m}-base`, s, 4.5]);
    list.push(['focus-ring', s, 3]);
  }
  for (const t of ['text-strong-950', 'text-sub-600']) list.push([t, 'bg-soft-200', 4.5]);
  list.push(['text-white-0', 'bg-strong-950', 4.5]);
  list.push(['static-white', 'primary-base', onFill]);
  for (const m of MEANINGS) {
    list.push(['static-white', `${m}-base`, onFill]);
    list.push([`${m}-dark`, `${m}-lighter`, 4.5]);
    list.push([`${m}-dark`, `${m}-light`, 4.5]);
  }
  return list;
}

const THEMES = [
  { name: 'light, accent A', scopes: [LIGHT], dark: false },
  { name: 'light, accent B', scopes: [LIGHT, ACCENT_B], dark: false },
  { name: 'dark, accent A', scopes: [LIGHT, DARK], dark: true },
  { name: 'dark, accent B', scopes: [LIGHT, DARK, ACCENT_B], dark: true },
];

describe('tokens', () => {
  it('every text and surface pair reaches 4.5 to 1', () => {
    const failures: string[] = [];
    for (const theme of THEMES) {
      const c = (token: string) => resolve(`--color-${token}`, theme.scopes);
      const ground = c('bg-white-0');
      for (const [fg, bg, min] of pairs(theme.dark)) {
        const ratio = contrast(c(fg), c(bg), ground);
        if (ratio < min) failures.push(`${theme.name}: ${fg} on ${bg} is ${ratio.toFixed(2)}, needs ${min}`);
      }
    }
    expect(failures).toEqual([]);
  });

  it('no colour value is written outside src/styles', () => {
    // Copied AlignUI source that draws a picture, not a theme colour: the colour picker's own
    // sample and handle, the empty-avatar artwork, the switch's alpha mask, the brand logos, the
    // avatar's own hairline. The gallery passes sample values to the colour picker.
    const allowed = new Set([
      'components/ui/color-picker.tsx',
      'components/ui/avatar.tsx',
      'components/ui/avatar-empty-icons.tsx',
      'components/ui/switch.tsx',
      'components/ui/social-button.tsx',
      'app/dev/UiGallery.tsx',
    ]);
    const colour = /#[0-9a-fA-F]{3,8}\b|\b(?:rgba?|hsla?|oklch|oklab|lab|lch|hwb)\(/;
    const found: string[] = [];
    const walk = (dir: string) => {
      for (const name of readdirSync(dir)) {
        const path = join(dir, name);
        const rel = relative(SRC, path).split('\\').join('/');
        if (statSync(path).isDirectory()) {
          if (rel !== 'styles') walk(path);
        } else if (/\.(tsx?|css)$/.test(name) && !allowed.has(rel)) {
          readFileSync(path, 'utf8')
            .split('\n')
            .forEach((line, i) => colour.test(line) && found.push(`${rel}:${i + 1}`));
        }
      }
    };
    walk(SRC);
    expect(found).toEqual([]);
  });

  it('no letter spacing is set on Arabic text', () => {
    const spacing = Object.entries(LIGHT).filter(([k]) => k.endsWith('--letter-spacing'));
    expect(spacing.length).toBeGreaterThan(0);
    expect(spacing.filter(([, v]) => !/^0(em|rem|px)?$/.test(v))).toEqual([]);
    expect(Object.keys(DARK).filter((k) => k.endsWith('--letter-spacing'))).toEqual([]);
    // and nothing in the code adds it back
    const found: string[] = [];
    const walk = (dir: string) => {
      for (const name of readdirSync(dir)) {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) walk(path);
        else if (/\.(tsx?|css)$/.test(name) && !name.endsWith('.test.ts')) {
          const text = readFileSync(path, 'utf8').replace(/--text-[\w-]+--letter-spacing:\s*0;/g, '');
          if (/\btracking-|letter-spacing/.test(text)) found.push(relative(SRC, path));
        }
      }
    };
    walk(SRC);
    expect(found).toEqual([]);
  });

  it('the two accent and the two typeface candidates are tokens', () => {
    for (const c of ['a', 'b']) {
      for (const step of ['base', 'darker', 'dark', 'alpha-10', 'alpha-16', 'alpha-24']) {
        expect(resolve(`--color-accent-${c}-${step}`, [LIGHT]), `accent ${c} ${step}`).toMatch(/^#/);
        expect(DARK[`--color-accent-${c}-${step}`], `dark accent ${c} ${step}`).toBeDefined();
      }
    }
    expect(LIGHT['--font-sans']).toContain('IBM Plex Sans Arabic');
    expect(block("[data-typeface='b']")['--font-sans']).toContain('Noto Sans Arabic');
    expect(LIGHT['--color-primary-base']).toBe('var(--color-accent-a-base)');
  });
});
