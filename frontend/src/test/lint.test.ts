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
