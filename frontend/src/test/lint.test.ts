import { ESLint } from 'eslint';
import { describe, expect, it } from 'vitest';

// Each fixture breaks one project rule; the lint must refuse it with that rule's message.
const refused: Record<string, RegExp> = {
  'inner-html.ts': /innerHTML/,
  'inner-html-computed.ts': /innerHTML/,
  'dangerously-set-inner-html.tsx': /dangerouslySetInnerHTML/,
  'money-parse-float.ts': /Money/,
  'money-number.ts': /Money/,
  'money-arithmetic.ts': /Money/,
  'money-destructured.ts': /Money/,
  'money-array.ts': /Money/,
  'money-compare.ts': /Money/,
  'money-plain-alias.ts': /string & \{\}/,
  'physical-class.tsx': /ml-2/,
  'arabic-in-code.tsx': /ar\.json/,
};

const eslint = new ESLint({ cwd: process.cwd(), ignore: false });

async function lint(file: string): Promise<string[]> {
  const [result] = await eslint.lintFiles([`eslint-fixtures/${file}`]);
  if (!result) throw new Error(`no lint result for ${file}`);
  return result.messages.map((m) => m.message);
}

describe('the project lint', () => {
  it.each(Object.entries(refused))('the lint refuses each fixture: %s', async (file, message) => {
    const messages = await lint(file);
    expect(messages.some((m) => message.test(m)), messages.join('\n')).toBe(true);
  });

  it('accepts the allowed fixture', async () => {
    expect(await lint('allowed.tsx')).toEqual([]);
  });
});

// The screen check (C6, UI-CHECK): a screen under src/features/ lays things out and styles nothing;
// a shared component is built from the base components. The fixtures stand in for those folders.
describe('the screen check', () => {
  it('refuses bg-red-500, text-sm, p-4 and a Radix import in a screen', async () => {
    expect(await lint('features/colour-class.tsx')).toEqual([expect.stringMatching(/"bg-red-500"/)]);
    expect(await lint('features/text-size-class.tsx')).toEqual([expect.stringMatching(/"text-sm"/)]);
    expect(await lint('features/spacing-class.tsx')).toEqual([expect.stringMatching(/"p-4"/)]);
    expect(await lint('features/radix-import.tsx')).toEqual([expect.stringMatching(/@radix-ui\/react-dialog/)]);
  });

  it.each([
    ['tv-block.tsx', /tv\(\)/],
    ['restyled-component.tsx', /"shadow-md"/],
    ['class-in-variable.tsx', /"font-bold"/],
    ['height-class.tsx', /"h-10"/],
    ['arbitrary-value.tsx', /"w-\[13px\]"/],
    ['state-variant.tsx', /"hover:grid"/],
    ['style-prop.tsx', /style/],
    ['css-import.tsx', /index\.css/],
    ['side-effect-import.tsx', /side effects/],
    ['class-lookup.tsx', /"bg-orange-500"/],
    ['class-imported.tsx', /cannot read/],
    ['class-spread.tsx', /"rounded-full"/],
    ['class-concatenated.tsx', /"text-red-600"/],
  ])('refuses the rest of the styling a screen could do: %s', async (file, message) => {
    expect(await lint(`features/${file}`)).toEqual([expect.stringMatching(message)]);
  });

  it('accepts grid, gap-4 and col-span-2 in a screen', async () => {
    expect(await lint('features/layout-only.tsx')).toEqual([]);
  });

  it('refuses a shared component that imports a Radix package directly', async () => {
    expect(await lint('features/shared/radix-import.tsx')).toEqual([
      expect.stringMatching(/@radix-ui\/react-popover/),
    ]);
    expect(await lint('features/shared/screen-import.tsx')).toEqual([expect.stringMatching(/@\/app\/router/)]);
    expect(await lint('features/shared/relative-import.tsx')).toEqual([expect.stringMatching(/src\/app\/router/)]);
    expect(await lint('features/shared/allowed.tsx')).toEqual([]);
  });
});
