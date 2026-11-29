import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { borderRadii, cn, shadows, texts } from './cn';

const theme = readFileSync('src/styles/tokens.css', 'utf8').split('.dark')[0] ?? '';
const names = (namespace: string) => [
  ...new Set([...theme.matchAll(new RegExp(`--${namespace}-([\\w.-]+?)\\s*:`, 'g'))].map((m) => m[1]).filter((n) => !n?.includes('--'))),
];

describe('cn', () => {
  it('knows every text, shadow and radius token of tokens.css', () => {
    expect(texts).toEqual(names('text'));
    expect(shadows).toEqual(names('shadow'));
    expect(borderRadii).toEqual(names('radius'));
  });

  it('keeps a text size and a text colour together, and lets the last size win', () => {
    expect(cn('text-paragraph-sm text-text-sub-600', 'text-label-md')).toBe('text-text-sub-600 text-label-md');
    expect(cn('shadow-regular-xs', 'shadow-regular-md')).toBe('shadow-regular-md');
    expect(cn('rounded-10', 'rounded-20')).toBe('rounded-20');
  });
});
