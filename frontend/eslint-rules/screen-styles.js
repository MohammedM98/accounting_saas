// The screen check of conventions C6 and UI-CHECK (PK-00-P4-05). Two rules:
// - `no-screen-styling`, for files under src/features/: a screen lays things out and styles nothing.
// - `shared-imports`, for files under src/components/shared/: a shared component is built from layer 2.
import path from 'node:path';

// Headless primitives the base components wrap. Above layer 2, a file uses the base component instead.
const PRIMITIVE = /^(?:@radix-ui\/|radix-ui$|react-aria-components$|cmdk$|react-day-picker$|react-otp-input$)/;
const VARIANTS = /^tailwind-variants$|\/utils\/tv$/;
const STYLESHEET = /\.(?:css|scss|sass|less)(?:\?|$)/;

// The layout set: grid, flex, gap, width, column span and order, with display and the grid and flex
// alignment that come with them. Anything else (colour, text size, spacing, height, typeface, weight,
// radius, shadow, an arbitrary value, a `!`) is the look, and the look belongs to the components.
const LAYOUT = new RegExp(
  `^(?:${[
    'grid|inline-grid|flex|inline-flex|block|inline-block|inline|hidden|contents',
    'grid-(?:cols|rows)-(?:\\d+|none|subgrid)',
    'grid-flow-(?:row|col|dense|row-dense|col-dense)',
    '(?:col|row)-(?:auto|span-(?:\\d+|full)|(?:start|end)-(?:\\d+|auto))',
    'flex-(?:row|row-reverse|col|col-reverse|wrap|wrap-reverse|nowrap|1|auto|initial|none)',
    '(?:grow|shrink)(?:-0)?',
    'basis-(?:\\d+(?:\\.5)?|\\d+/\\d+|full|auto)',
    'order-(?:\\d+|first|last|none)',
    'gap(?:-[xy])?-(?:\\d+(?:\\.5)?|px)',
    '(?:min-|max-)?w-(?:\\d+(?:\\.5)?|\\d+/\\d+|px|auto|full|screen|min|max|fit|3xs|2xs|xs|sm|md|lg|xl|[2-7]xl|prose|none)',
    '(?:justify|items|content|self|place-content|place-items|place-self|justify-items|justify-self)-(?:start|end|center|between|around|evenly|stretch|baseline|normal|auto)',
  ].join('|')})$`,
);
// Only a breakpoint may change the layout; hover, focus, dark and the rest change the look.
const BREAKPOINT = /^(?:max-)?(?:sm|md|lg|xl|2xl)$/;
const CLASS_HELPERS = new Set(['cn', 'clsx', 'cx', 'twMerge', 'twJoin']);
const CLASS_PROP = /^class(?:Name)?$|ClassName$/;

function isLayout(cls) {
  const parts = cls.split(':');
  const base = parts.pop();
  return parts.every((p) => BREAKPOINT.test(p)) && LAYOUT.test(base);
}

function findVariable(scope, name) {
  for (let s = scope; s; s = s.upper) {
    const v = s.set.get(name);
    if (v) return v;
  }
  return null;
}

/** The expression a `const` name of this file stands for, or undefined when the check cannot read it. */
function resolve(node, scope) {
  const def = findVariable(scope, node.name)?.defs[0];
  const plain = def?.node.type === 'VariableDeclarator' && def.node.id.type === 'Identifier';
  return plain && def.parent?.kind === 'const' ? def.node.init : undefined;
}

function propName(p) {
  if (p.type !== 'Property') return undefined;
  return p.key.type === 'Identifier' && !p.computed ? p.key.name : p.key.value;
}

/**
 * Every piece of class text an expression can produce, with the node that wrote it. A piece the check
 * cannot follow (an import, a parameter, a call other than cn()) comes back as `{ node, unreadable }`.
 */
function classTexts(node, scope, seen = new Set()) {
  if (!node || seen.has(node)) return [];
  seen.add(node);
  const all = (nodes) => nodes.flatMap((n) => classTexts(n, scope, seen));
  const unreadable = [{ node, unreadable: true }];
  switch (node.type) {
    case 'Literal':
      return typeof node.value === 'string' ? [{ node, text: node.value }] : [];
    case 'TemplateLiteral':
      return [...node.quasis.map((q) => ({ node: q, text: q.value.cooked ?? '' })), ...all(node.expressions)];
    case 'BinaryExpression':
      return node.operator === '+' ? all([node.left, node.right]) : unreadable;
    case 'ConditionalExpression':
      return all([node.consequent, node.alternate]);
    case 'LogicalExpression':
      // `wide && 'w-full'`: the left side of && is the condition.
      return all(node.operator === '&&' ? [node.right] : [node.left, node.right]);
    case 'CallExpression':
      return node.callee.type === 'Identifier' && CLASS_HELPERS.has(node.callee.name) ? all(node.arguments) : unreadable;
    case 'ArrayExpression':
      return all(node.elements);
    case 'ObjectExpression':
      // clsx's `{ 'class-name': condition }`: the keys are the classes.
      return node.properties.flatMap((p) => {
        const name = propName(p);
        return typeof name === 'string' ? [{ node: p.key, text: name }] : [{ node: p, unreadable: true }];
      });
    case 'TSAsExpression':
    case 'TSSatisfiesExpression':
    case 'TSNonNullExpression':
      return classTexts(node.expression, scope, seen);
    case 'Identifier': {
      if (node.name === 'undefined') return [];
      const init = resolve(node, scope);
      return init ? classTexts(init, scope, seen) : unreadable;
    }
    case 'MemberExpression': {
      // `styles.box` reads that value; `tone[kind]` could be any of them, so it reads them all.
      const object = node.object.type === 'Identifier' ? resolve(node.object, scope) : node.object;
      if (object?.type !== 'ObjectExpression') return unreadable;
      const key = !node.computed ? node.property.name : node.property.type === 'Literal' ? node.property.value : null;
      const values = object.properties.filter((p) => key === null || propName(p) === key).map((p) => p.value);
      return values.length ? all(values) : unreadable;
    }
    default:
      return unreadable;
  }
}

function importSources(check) {
  const fromNode = (node) => node.source && typeof node.source.value === 'string' && check(node.source);
  return {
    ImportDeclaration: fromNode,
    ExportNamedDeclaration: fromNode,
    ExportAllDeclaration: fromNode,
    ImportExpression: fromNode,
  };
}

const noScreenStyling = {
  meta: {
    type: 'problem',
    messages: {
      cls: '"{{cls}}" is not a layout class: a screen uses only grid, flex, gap, width, column span and order, and the look comes from the components (C6, UI-CHECK).',
      primitive: 'A screen uses the base component in src/components/ui/, not "{{source}}" directly (C6).',
      variants: 'A screen defines no tv() block: a variant is added in the component\'s own file (C6).',
      stylesheet: 'A screen brings no stylesheet of its own ("{{source}}"): styles live in src/styles/ (C6).',
      style: 'A screen sets no inline style: the look comes from the components (C6).',
      unreadable:
        'The check cannot read this class value: a screen writes its classes out here, as strings, consts of this file or cn() of those (C6, UI-CHECK).',
      sideEffect: 'A screen imports nothing for its side effects ("{{source}}"); a stylesheet belongs in src/styles/ (C6).',
    },
    schema: [],
  },
  create(context) {
    const reported = new Set();
    const checkClasses = (expression) => {
      const scope = context.sourceCode.getScope(expression);
      for (const { node, text, unreadable } of classTexts(expression, scope)) {
        if (reported.has(node)) continue;
        const bad = unreadable ? null : text.split(/\s+/).find((cls) => cls && !isLayout(cls));
        if (unreadable || bad) {
          reported.add(node);
          context.report(unreadable ? { node, messageId: 'unreadable' } : { node, messageId: 'cls', data: { cls: bad } });
        }
      }
    };
    return {
      ...importSources((node) => {
        const source = node.value;
        if (PRIMITIVE.test(source)) context.report({ node, messageId: 'primitive', data: { source } });
        else if (VARIANTS.test(source)) context.report({ node, messageId: 'variants' });
        else if (STYLESHEET.test(source)) context.report({ node, messageId: 'stylesheet', data: { source } });
        else if (node.parent.type === 'ImportDeclaration' && node.parent.specifiers.length === 0) {
          context.report({ node, messageId: 'sideEffect', data: { source } });
        }
      }),
      JSXAttribute(node) {
        const name = node.name.type === 'JSXIdentifier' ? node.name.name : '';
        if (name === 'style') context.report({ node, messageId: 'style' });
        else if (CLASS_PROP.test(name) && node.value) {
          checkClasses(node.value.type === 'JSXExpressionContainer' ? node.value.expression : node.value);
        }
      },
      // `{ className: '…' }` in a props object, spread onto a component or passed on.
      Property(node) {
        if (node.parent.type === 'ObjectExpression' && CLASS_PROP.test(propName(node) ?? '')) checkClasses(node.value);
      },
      CallExpression(node) {
        if (node.callee.type === 'Identifier' && CLASS_HELPERS.has(node.callee.name)) checkClasses(node);
      },
    };
  },
};

// Layer 3 imports layers 1 and 2 and its own helpers only: never a screen, the app, or a primitive.
const SHARED_ALIAS = /^@\/(?:components\/(?:ui|shared)|utils|hooks|lib)(?:\/|$)/;
const SHARED_DIRS = ['components/ui', 'components/shared', 'utils', 'hooks', 'lib'];

const sharedImports = {
  meta: {
    type: 'problem',
    messages: {
      primitive: 'A shared component is built from the base components in src/components/ui/, not from "{{source}}" directly (C6).',
      layer: 'A shared component imports only from components/ui, components/shared, utils, hooks and lib, not "{{source}}" (C6).',
    },
    schema: [],
  },
  create(context) {
    const src = path.join(import.meta.dirname, '..', 'src');
    const inShared = (source) => {
      if (source.startsWith('@/')) return SHARED_ALIAS.test(source);
      const rel = path.relative(src, path.resolve(path.dirname(context.filename), source)).split(path.sep).join('/');
      return SHARED_DIRS.some((dir) => rel === dir || rel.startsWith(`${dir}/`));
    };
    return importSources((node) => {
      const source = node.value;
      if (PRIMITIVE.test(source)) context.report({ node, messageId: 'primitive', data: { source } });
      else if ((source.startsWith('@/') || source.startsWith('.')) && !inShared(source)) {
        context.report({ node, messageId: 'layer', data: { source } });
      }
    });
  },
};

export default { rules: { 'no-screen-styling': noScreenStyling, 'shared-imports': sharedImports } };
