import js from '@eslint/js';
import reactHooks from 'eslint-plugin-react-hooks';
import globals from 'globals';
import tseslint from 'typescript-eslint';
import screen from './eslint-rules/screen-styles.js';

// Physical left/right classes (C6, ui-prompts 1.5), checked on every string, since a class list can be
// built anywhere: ml- mr- pl- pr- left- right- scroll-m/p-l/r space-x-; border-l/r and rounded-l/r,
// rounded-tl/tr/bl/br (with or without a value); text-, float-, clear-, bg-, object- and origin- left/right.
// `ltr:` and `rtl:` variants are refused too: a logical class does the same in both directions.
const PHYSICAL_CLASS =
  /(?:^|[\s"'`:!])(-?(?:(?:m[lr]|p[lr]|left|right|space-x|scroll-m[lr]|scroll-p[lr])-\S*|(?:border-[lr]|rounded-[lr]|rounded-[tb][lr])(?:-\S*)?(?=$|[\s"'`])|(?:text|float|clear|bg|object|origin)-(?:(?:top|bottom)-)?(?:left|right)\b))/;

const ARABIC = /[\u0600-\u06FF\u0750-\u077F\u08A0-\u08FF\uFB50-\uFDFF\uFE70-\uFEFF]/;

/**
 * True when the expression's type is `Money` (or a union holding it). `Money` is declared
 * `string & {}` (lib/money.ts), so TypeScript keeps its name through arrays, callbacks and generics.
 */
function isMoney(checker, tsNode) {
  const type = checker.getTypeAtLocation(tsNode);
  return [type, ...(type.isUnion() ? type.types : [])].some((t) => t.aliasSymbol?.name === 'Money');
}

// SB-10: user text never reaches the page as HTML.
const RAW_HTML = [
  {
    selector: "JSXAttribute[name.name='dangerouslySetInnerHTML'], Property[key.name='dangerouslySetInnerHTML']",
    message: 'No dangerouslySetInnerHTML: put user text on screen as text (SB-10).',
  },
  {
    selector:
      'MemberExpression[property.name=/^(innerHTML|outerHTML|insertAdjacentHTML|write|writeln|createContextualFragment)$/], MemberExpression[property.value=/^(innerHTML|outerHTML|insertAdjacentHTML)$/]',
    message:
      'No innerHTML, outerHTML, insertAdjacentHTML, document.write or createContextualFragment: set textContent instead (SB-10).',
  },
];

const NUMERIC = new Set(['parseFloat', 'parseInt', 'Number', 'BigInt']);
const OPERATORS = new Set(['+', '-', '*', '/', '%', '**', '<', '>', '<=', '>=']);

const project = {
  rules: {
    'no-money-arithmetic': {
      meta: {
        type: 'problem',
        messages: {
          money:
            'A Money value is a string: show it with lib/money.ts, never turn it into a number, calculate or compare with it (R-09).',
          plainAlias: 'Declare Money as `string & {}` so the lint can follow it (R-09).',
        },
        schema: [],
      },
      create(context) {
        const services = context.sourceCode.parserServices;
        if (!services?.program) return {};
        const checker = services.program.getTypeChecker();
        const check = (node) => {
          if (node && isMoney(checker, services.esTreeNodeToTSNodeMap.get(node))) {
            context.report({ node, messageId: 'money' });
          }
        };
        // `parseFloat(x)`, `Math.round(x)`, `Number.parseFloat(x)`, also through `globalThis.` or `window.`.
        const numericCall = (callee) => {
          if (callee.type === 'MemberExpression' && ['globalThis', 'window', 'self'].includes(callee.object.name)) {
            callee = callee.property;
          }
          if (callee.type === 'Identifier') return NUMERIC.has(callee.name);
          return callee.type === 'MemberExpression' && ['Math', 'Number'].includes(callee.object.name);
        };
        return {
          CallExpression(node) {
            if (numericCall(node.callee)) node.arguments.forEach(check);
          },
          BinaryExpression(node) {
            if (OPERATORS.has(node.operator)) {
              check(node.left);
              check(node.right);
            }
          },
          AssignmentExpression(node) {
            if (node.operator !== '=') {
              check(node.left);
              check(node.right);
            }
          },
          UnaryExpression(node) {
            if (node.operator === '+' || node.operator === '-') check(node.argument);
          },
          UpdateExpression(node) {
            check(node.argument);
          },
          // A plain `type Money = string` loses its name in TypeScript, and the checks above go blind.
          "TSTypeAliasDeclaration[id.name='Money'] > TSStringKeyword"(node) {
            context.report({ node, messageId: 'plainAlias' });
          },
        };
      },
    },
    'no-physical-direction-class': {
      meta: {
        type: 'problem',
        messages: {
          physical: 'Use a logical class instead of "{{cls}}" (ms-, me-, ps-, pe-, start-, end-, text-start; C6).',
        },
        schema: [],
      },
      create(context) {
        const check = (node, text) => {
          const m = typeof text === 'string' ? PHYSICAL_CLASS.exec(text) : null;
          if (m) context.report({ node, messageId: 'physical', data: { cls: m[1] } });
        };
        return {
          Literal: (node) => !node.parent.type.endsWith('Declaration') && check(node, node.value),
          TemplateElement: (node) => check(node, node.value.cooked),
        };
      },
    },
  },
};

export default tseslint.config(
  { ignores: ['dist', 'dist-e2e', 'playwright-report', 'test-results', 'node_modules', 'eslint-fixtures'] },
  {
    files: ['**/*.{ts,tsx,js}'],
    extends: [js.configs.recommended, ...tseslint.configs.recommended],
    languageOptions: {
      globals: { ...globals.browser, ...globals.node },
      parserOptions: {
        projectService: { allowDefaultProject: ['eslint.config.js', 'eslint-rules/*.js'] },
        tsconfigRootDir: import.meta.dirname,
      },
    },
    plugins: { 'react-hooks': reactHooks, project },
    rules: {
      ...reactHooks.configs.recommended.rules,
      'project/no-money-arithmetic': 'error',
      'project/no-physical-direction-class': 'error',
      'no-restricted-syntax': [
        'error',
        ...RAW_HTML,
      ],
    },
  },
  {
    // Arabic text lives only in src/locales/ar.json (C1); tests may name the Arabic they expect.
    files: ['src/**/*.{ts,tsx}', 'eslint-fixtures/**/*.{ts,tsx}'],
    ignores: ['**/*.test.{ts,tsx}', 'src/test/**'],
    rules: {
      'no-restricted-syntax': [
        'error',
        ...RAW_HTML,
        {
          selector: `Literal[value=${ARABIC}], JSXText[value=${ARABIC}], TemplateElement[value.cooked=${ARABIC}]`,
          message: 'Arabic text belongs in src/locales/ar.json, read through react-i18next (C1).',
        },
      ],
    },
  },
  {
    // The screen check (C6, UI-CHECK): a screen styles nothing itself. Its fixtures stand in for src/features/.
    files: ['src/features/**/*.{ts,tsx}', 'eslint-fixtures/features/**/*.{ts,tsx}'],
    ignores: ['**/*.test.{ts,tsx}', 'eslint-fixtures/features/shared/**'],
    plugins: { screen },
    rules: { 'screen/no-screen-styling': 'error' },
  },
  {
    // A shared component is built from the base components (C6).
    files: ['src/components/shared/**/*.{ts,tsx}', 'eslint-fixtures/features/shared/**/*.{ts,tsx}'],
    ignores: ['**/*.test.{ts,tsx}'],
    plugins: { screen },
    rules: { 'screen/shared-imports': 'error' },
  },
);
