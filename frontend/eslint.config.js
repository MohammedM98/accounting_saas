import js from '@eslint/js';
import reactHooks from 'eslint-plugin-react-hooks';
import globals from 'globals';
import ts from 'typescript';
import tseslint from 'typescript-eslint';

// Physical left/right classes (C6, ui-prompts 1.5): ml- mr- pl- pr- left- right- text-left text-right,
// border-l/r, rounded-l/r and rounded-tl/tr/bl/br (with or without a value), space-x-, float-left/right.
const PHYSICAL_CLASS =
  /(?:^|[\s"'`:!])(-?(?:(?:m[lr]|p[lr]|left|right|space-x|scroll-m[lr]|scroll-p[lr])-\S*|(?:border-[lr]|rounded-[lr]|rounded-[tb][lr])(?:-\S*)?(?=$|[\s"'`])|(?:text|float|clear)-(?:left|right)\b))/;

const ARABIC = /[\u0600-\u06FF\u0750-\u077F\u08A0-\u08FF\uFB50-\uFDFF\uFE70-\uFEFF]/;

const MONEY_TYPE = /\bMoney\b/;

/**
 * True when the expression is typed `Money` where it is declared: a variable, parameter, property or
 * function return written `: Money`, followed through plain copies (`const t = invoice.total`) and
 * destructuring (`const { total } = invoice`). `Money` is a plain string alias, so its name survives
 * only in the declarations, not in the checked type.
 */
function isMoney(checker, expr, depth = 0) {
  if (depth > 5) return false;
  while (ts.isParenthesizedExpression(expr) || ts.isNonNullExpression(expr)) expr = expr.expression;
  if (ts.isCallExpression(expr)) {
    const type = checker.getResolvedSignature(expr)?.declaration?.type;
    return !!type && MONEY_TYPE.test(type.getText());
  }
  const at = ts.isPropertyAccessExpression(expr)
    ? expr.name
    : ts.isElementAccessExpression(expr)
      ? expr.argumentExpression
      : ts.isIdentifier(expr)
        ? expr
        : null;
  const symbol = at && checker.getSymbolAtLocation(at);
  return (symbol?.declarations ?? []).some((d) => declaredMoney(checker, d, depth + 1));
}

function declaredMoney(checker, decl, depth) {
  if (decl.type) return MONEY_TYPE.test(decl.type.getText());
  if (ts.isVariableDeclaration(decl) && decl.initializer && ts.isIdentifier(decl.name)) {
    return isMoney(checker, decl.initializer, depth);
  }
  if (ts.isBindingElement(decl) && ts.isObjectBindingPattern(decl.parent)) {
    const name = (decl.propertyName ?? decl.name).getText();
    const property = checker.getTypeAtLocation(decl.parent).getProperty(name);
    return (property?.declarations ?? []).some((d) => declaredMoney(checker, d, depth + 1));
  }
  return false;
}

// SB-10: user text never reaches the page as HTML.
const RAW_HTML = [
  {
    selector: "JSXAttribute[name.name='dangerouslySetInnerHTML'], Property[key.name='dangerouslySetInnerHTML']",
    message: 'No dangerouslySetInnerHTML: put user text on screen as text (SB-10).',
  },
  {
    selector: 'MemberExpression[property.name=/^(innerHTML|outerHTML|insertAdjacentHTML)$/]',
    message: 'No innerHTML, outerHTML or insertAdjacentHTML: set textContent instead (SB-10).',
  },
];

const project = {
  rules: {
    'no-money-arithmetic': {
      meta: {
        type: 'problem',
        messages: {
          money:
            'A Money value is a string: show it with lib/money.ts, never turn it into a number or calculate with it (R-09).',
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
        const NUMERIC = new Set(['parseFloat', 'parseInt', 'Number', 'BigInt']);
        return {
          CallExpression(node) {
            const c = node.callee;
            const numeric =
              (c.type === 'Identifier' && NUMERIC.has(c.name)) ||
              (c.type === 'MemberExpression' &&
                c.object.type === 'Identifier' &&
                (c.object.name === 'Math' || (c.object.name === 'Number' && c.property.type === 'Identifier')));
            if (numeric) node.arguments.forEach(check);
          },
          BinaryExpression(node) {
            if (['+', '-', '*', '/', '%', '**'].includes(node.operator)) {
              check(node.left);
              check(node.right);
            }
          },
          AssignmentExpression(node) {
            if (['+=', '-=', '*=', '/=', '%=', '**='].includes(node.operator)) {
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
          Literal: (node) => check(node, node.value),
          TemplateElement: (node) => check(node, node.value.cooked),
        };
      },
    },
  },
};

export default tseslint.config(
  { ignores: ['dist', 'node_modules', 'eslint-fixtures'] },
  {
    files: ['**/*.{ts,tsx,js}'],
    extends: [js.configs.recommended, ...tseslint.configs.recommended],
    languageOptions: {
      globals: { ...globals.browser, ...globals.node },
      parserOptions: {
        projectService: { allowDefaultProject: ['eslint.config.js'] },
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
);
