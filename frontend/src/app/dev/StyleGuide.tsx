import * as React from 'react';
import { Trans, useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { RiAddLine, RiDownloadLine, RiFileList3Line, RiHandCoinLine, RiLockLine } from '@remixicon/react';

import * as Button from '@/components/ui/button';
import * as SegmentedControl from '@/components/ui/segmented-control';
import { useTheme, type Theme } from '@/hooks/use-theme';
import { cn } from '@/utils/cn';

// `/dev/style` (PK-00-P4-04, UI-2): every design token by its name, and the two accent and the two
// typeface candidates side by side for the owner's choice in PK-00-P4-12. The page names tokens and
// reads their values from the CSS; it types no value of its own.

const NEUTRAL = ['0', '50', '100', '200', '300', '400', '450', '500', '600', '700', '800', '900', '950'].map(
  (step) => `gray-${step}`,
);
const SURFACES = ['bg-ground', 'bg-white-0', 'bg-weak-50', 'bg-soft-200', 'bg-sub-300', 'bg-surface-800', 'bg-strong-950'];
const STROKES = ['stroke-soft-200', 'stroke-sub-300', 'stroke-strong-950'];
const TEXTS = ['text-strong-950', 'text-sub-600', 'text-soft-400', 'text-disabled-300'];
const ACCENT_STEPS = ['base', 'darker', 'dark', 'alpha-24', 'alpha-16', 'alpha-10'];
const MEANINGS = ['error', 'warning', 'success', 'information', 'locked'] as const;
const MEANING_STEPS = ['base', 'dark', 'light', 'lighter'];
const CHART = ['chart-series-1', 'chart-series-2', 'chart-rank-1', 'chart-rank-2', 'chart-rank-3', 'chart-rank-4', 'chart-loss', 'chart-axis', 'chart-grid'];
const TYPE_SCALE = [
  'title-h4', 'title-h5', 'title-h6', 'label-lg', 'label-md', 'label-sm', 'label-xs',
  'paragraph-lg', 'paragraph-md', 'paragraph-sm', 'paragraph-xs', 'subheading-sm', 'subheading-xs',
];
// Tailwind writes a class name only when it reads it whole in the source, so each size is listed.
const TYPE_CLASS: Record<string, string> = {
  'title-h4': 'text-title-h4', 'title-h5': 'text-title-h5', 'title-h6': 'text-title-h6',
  'label-lg': 'text-label-lg', 'label-md': 'text-label-md', 'label-sm': 'text-label-sm', 'label-xs': 'text-label-xs',
  'paragraph-lg': 'text-paragraph-lg', 'paragraph-md': 'text-paragraph-md', 'paragraph-sm': 'text-paragraph-sm',
  'paragraph-xs': 'text-paragraph-xs', 'subheading-sm': 'text-subheading-sm', 'subheading-xs': 'text-subheading-xs',
};
const SPACING = [1, 2, 3, 4, 5, 6, 8, 10, 12, 16];
const SPACING_CLASS: Record<number, string> = {
  1: 'w-1', 2: 'w-2', 3: 'w-3', 4: 'w-4', 5: 'w-5', 6: 'w-6', 8: 'w-8', 10: 'w-10', 12: 'w-12', 16: 'w-16',
};
const RADIUS = [
  ['rounded-lg', 'control'],
  ['rounded-10', 'control'],
  ['rounded-2xl', 'panel'],
  ['rounded-20', 'panel'],
] as const;
const SHADOWS = ['shadow-regular-xs', 'shadow-regular-sm', 'shadow-regular-md'];

// Placeholder figures, written as the API's strings; the bar lengths are their drawn sizes.
const COLUMNS = [
  { sales: '42.6', purchases: '30.1', h1: 64, h2: 45 },
  { sales: '38.2', purchases: '33.9', h1: 57, h2: 51 },
  { sales: '51.4', purchases: '29.7', h1: 77, h2: 45 },
  { sales: '47.0', purchases: '36.5', h1: 71, h2: 55 },
  { sales: '55.8', purchases: '31.2', h1: 84, h2: 47 },
  { sales: '60.3', purchases: '38.8', h1: 90, h2: 58 },
];
const RANKED = [
  { value: '84.2', width: 100 },
  { value: '61.5', width: 73 },
  { value: '40.9', width: 49 },
  { value: '22.4', width: 27 },
];
const RANK_FILL = ['bg-chart-rank-1', 'bg-chart-rank-2', 'bg-chart-rank-3', 'bg-chart-rank-4'];

// The value of a token as the CSS gives it, read again when the theme changes. Written into the DOM
// after the theme class is set (a plain effect runs after the theme provider's layout effect).
function TokenValue({ name, className }: { name: string; className?: string }) {
  const { theme } = useTheme();
  const ref = React.useRef<HTMLElement>(null);
  React.useEffect(() => {
    if (ref.current) ref.current.textContent = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
  }, [name, theme]);
  return <code ref={ref} dir='ltr' className={cn('font-mono text-paragraph-xs text-text-soft-400', className)} />;
}

function Block({ title, children, id }: { title: string; children: React.ReactNode; id: string }) {
  return (
    <section
      aria-labelledby={id}
      className='flex flex-col gap-4 rounded-2xl bg-bg-white-0 p-4 shadow-regular-xs ring-1 ring-inset ring-stroke-soft-200 md:p-6'
    >
      <h2 id={id} className='text-label-lg text-text-strong-950'>
        {title}
      </h2>
      {children}
    </section>
  );
}

function Swatches({ title, tokens }: { title: string; tokens: string[] }) {
  return (
    <div className='flex flex-col gap-2'>
      <h3 className='text-label-sm text-text-sub-600'>{title}</h3>
      <ul className='grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-4'>
        {tokens.map((token) => (
          <li key={token} className='flex items-center gap-3 rounded-lg p-1.5 ring-1 ring-inset ring-stroke-soft-200'>
            <span
              aria-hidden='true'
              className='size-9 shrink-0 rounded-md ring-1 ring-inset ring-stroke-soft-200'
              style={{ background: `var(--color-${token})` }}
            />
            <span className='flex min-w-0 flex-col'>
              <code className='truncate font-mono text-paragraph-xs text-text-strong-950' dir='ltr'>
                {token}
              </code>
              <TokenValue name={`--color-${token}`} />
            </span>
          </li>
        ))}
      </ul>
    </div>
  );
}

function AccentSample({ candidate }: { candidate: 'a' | 'b' }) {
  const { t } = useTranslation();
  return (
    <div data-accent={candidate} className='flex flex-col gap-4 rounded-2xl bg-bg-ground p-3 md:p-4'>
      <div className='flex flex-col gap-1'>
        <h3 className='text-label-md text-text-strong-950'>{t(`dev.style.candidates.${candidate}`)}</h3>
        <p className='text-paragraph-sm text-text-sub-600'>{t(`dev.style.candidates.${candidate}_why`)}</p>
      </div>

      {/* the active navigation item: raised on white, a hairline ring, a short accent bar on its start edge */}
      <div className='flex flex-col gap-1'>
        <span className='text-label-xs text-text-soft-400'>{t('dev.style.candidates.nav')}</span>
        <div className='relative flex h-9 items-center gap-2 rounded-lg bg-bg-white-0 px-3 text-label-sm text-text-strong-950 shadow-regular-xs ring-1 ring-inset ring-stroke-soft-200'>
          <span aria-hidden='true' className='absolute inset-y-2 start-0 w-1 rounded-e-full bg-primary-base' />
          <RiFileList3Line aria-hidden='true' className='size-5 text-primary-base' />
          {t('dev.style.candidates.nav_active')}
        </div>
        <div className='flex h-9 items-center gap-2 rounded-lg px-3 text-label-sm text-text-sub-600'>
          <RiHandCoinLine aria-hidden='true' className='size-5 text-text-soft-400' />
          {t('dev.style.candidates.nav_other')}
        </div>
      </div>

      <div className='flex flex-wrap items-center gap-3'>
        <Button.Root variant='primary' mode='filled' size='small'>
          <Button.Icon as={RiAddLine} />
          {t('dev.style.candidates.primary')}
        </Button.Root>
        <Button.Root variant='neutral' mode='stroke' size='small'>
          <Button.Icon as={RiDownloadLine} />
          {t('dev.style.candidates.secondary')}
        </Button.Root>
        <a href='#ledger' className='text-label-sm text-primary-base underline-offset-4 hover:underline'>
          {t('dev.style.candidates.link')}
        </a>
      </div>

      {/* the selected table row: the accent's 10 % tint and a thin bar on its start edge */}
      <div className='flex flex-col gap-1'>
        <span className='text-label-xs text-text-soft-400'>{t('dev.style.candidates.row')}</span>
        <div className='relative flex h-11 items-center justify-between rounded-lg bg-primary-alpha-10 px-3 text-paragraph-sm text-text-strong-950'>
          <span aria-hidden='true' className='absolute inset-y-0 start-0 w-0.5 bg-primary-base' />
          <bdi className='num font-mono'>SI-2026-00042</bdi>
          <bdi className='num'>1,250.00</bdi>
        </div>
      </div>

      <div className='flex flex-wrap items-end gap-6'>
        <div className='flex flex-col gap-1'>
          <span className='text-label-xs text-text-soft-400'>{t('dev.style.candidates.pager')}</span>
          <div className='flex gap-1'>
            {['1', '2', '3'].map((page) => (
              <span
                key={page}
                aria-current={page === '2' ? 'page' : undefined}
                className={cn(
                  'num flex size-8 items-center justify-center rounded-lg text-label-sm',
                  page === '2'
                    ? 'bg-primary-base text-static-white'
                    : 'text-text-sub-600 ring-1 ring-inset ring-stroke-soft-200',
                )}
              >
                {page}
              </span>
            ))}
          </div>
        </div>
        <div className='flex flex-col gap-1'>
          <span className='text-label-xs text-text-soft-400'>{t('dev.style.candidates.focus')}</span>
          <span className='flex h-8 items-center rounded-lg bg-bg-white-0 px-3 text-label-sm text-text-strong-950 shadow-button-primary-focus ring-1 ring-inset ring-stroke-soft-200'>
            {t('dev.style.candidates.secondary')}
          </span>
        </div>
      </div>
    </div>
  );
}

function Ledger({ figures }: { figures: 'sans' | 'mono' }) {
  const { t } = useTranslation();
  const num = cn('num', figures === 'mono' && 'font-mono');
  // placeholder balances as the API's strings: a negative, a zero, and the API's total
  const rows = [
    ['1101', 'r1', '1,250.00'],
    ['1111', 'r2', '-30.25'],
    ['1140', 'r3', '0.00'],
    ['2201', 'r4', '172.41'],
  ];
  const cell = 'h-table-row px-table-cell text-start';
  return (
    <table className='w-full border-collapse text-paragraph-sm'>
      <caption className='sr-only'>{t('dev.style.ledger.caption')}</caption>
      <thead>
        <tr className='bg-bg-weak-50 text-text-sub-600'>
          <th scope='col' className={cn(cell, 'rounded-s-lg font-normal')}>{t('dev.style.ledger.code')}</th>
          <th scope='col' className={cn(cell, 'w-1/2 font-normal')}>{t('dev.style.ledger.name')}</th>
          <th scope='col' className={cn(cell, 'rounded-e-lg font-normal')}>{t('dev.style.ledger.balance')}</th>
        </tr>
      </thead>
      <tbody className='text-text-strong-950'>
        {rows.map(([code, name, balance]) => (
          <tr key={code} className='border-b border-stroke-soft-200'>
            <td className={cell}><bdi className='num font-mono'>{code}</bdi></td>
            <td className={cell}>{t(`dev.style.ledger.${name}`)}</td>
            <td className={cell}><bdi className={num}>{balance}</bdi></td>
          </tr>
        ))}
        {/* the signature: the ledger's double rule above the totals row */}
        <tr className='border-t-[3px] border-double border-stroke-sub-300 text-label-sm'>
          <td className={cell} colSpan={2}>{t('dev.style.ledger.total')}</td>
          <td className={cell}><bdi className={num}>1,392.16</bdi></td>
        </tr>
      </tbody>
    </table>
  );
}

function TypeSample({ candidate }: { candidate: 'a' | 'b' }) {
  const { t } = useTranslation();
  const lines = t('dev.style.type.lines', { returnObjects: true }) as string[];
  return (
    <div data-typeface={candidate} className='flex flex-col gap-4 rounded-2xl bg-bg-ground p-3 md:p-4'>
      <div className='flex flex-col gap-1'>
        <h3 className='text-label-md text-text-strong-950'>{t(`dev.style.type.${candidate}`)}</h3>
        <p className='text-paragraph-sm text-text-sub-600'>{t(`dev.style.type.${candidate}_why`)}</p>
      </div>
      <div className='flex flex-col gap-2 rounded-xl bg-bg-white-0 p-4 ring-1 ring-inset ring-stroke-soft-200'>
        <p className='text-title-h5 text-text-strong-950'>{lines[0]}</p>
        <p className='text-label-lg text-text-strong-950'>{lines[1]}</p>
        <p className='text-label-md text-text-sub-600'>{lines[2]}</p>
        <p className='text-paragraph-md text-text-strong-950'>
          <Trans i18nKey='dev.style.type.posting' components={{ num: <bdi className='num' /> }} />
        </p>
        <p className='text-paragraph-sm text-text-strong-950'>
          <Trans i18nKey='dev.style.type.invoice' components={{ num: <bdi className='num' /> }} />
        </p>
        <p className='flex gap-4 text-paragraph-md text-text-strong-950'>
          <bdi className='num' dir='ltr'>-30.25</bdi>
          <bdi className='num' dir='ltr'>+12%</bdi>
        </p>
        <p className='text-paragraph-sm text-text-sub-600'>{t('dev.style.type.paragraph')}</p>
        <p className='text-paragraph-xs text-text-soft-400'>
          {t('dev.style.type.glossary')}: {t('dev.style.type.glossary_words')}
        </p>
      </div>
      <div className='flex flex-col gap-2 overflow-x-auto rounded-xl bg-bg-white-0 p-2 ring-1 ring-inset ring-stroke-soft-200'>
        <span className='px-1 text-label-xs text-text-soft-400'>{t('dev.style.type.sans')}</span>
        <Ledger figures='sans' />
        <span className='px-1 text-label-xs text-text-soft-400'>{t('dev.style.type.mono')}</span>
        <Ledger figures='mono' />
      </div>
    </div>
  );
}

const MEANING_ICON: Record<(typeof MEANINGS)[number], string> = {
  error: 'bg-error-lighter text-error-dark',
  warning: 'bg-warning-lighter text-warning-dark',
  success: 'bg-success-lighter text-success-dark',
  information: 'bg-information-lighter text-information-dark',
  locked: 'bg-locked-lighter text-locked-dark',
};
const MEANING_DOT: Record<(typeof MEANINGS)[number], string> = {
  error: 'bg-error-base',
  warning: 'bg-warning-base',
  success: 'bg-success-base',
  information: 'bg-information-base',
  locked: 'bg-locked-base',
};

function Charts() {
  const { t } = useTranslation();
  const months = t('dev.style.chart.months', { returnObjects: true }) as string[];
  const customers = t('dev.style.chart.customers', { returnObjects: true }) as string[];
  // Right to left: the first month on the start (right) side, the value axis on the start side.
  const W = 360;
  const H = 120;
  const step = W / COLUMNS.length;
  return (
    <div className='grid grid-cols-1 gap-4 lg:grid-cols-3'>
      <figure className='flex flex-col gap-3 lg:col-span-2'>
        <figcaption className='text-label-sm text-text-strong-950'>{t('dev.style.chart.columns')}</figcaption>
        <ul className='flex gap-4 text-paragraph-xs text-text-sub-600'>
          <li className='flex items-center gap-1.5'>
            <span aria-hidden='true' className='size-2.5 rounded-sm bg-chart-series-1' />
            {t('dev.style.chart.sales')} <bdi className='num text-text-strong-950'>{COLUMNS[COLUMNS.length - 1]?.sales}</bdi>
          </li>
          <li className='flex items-center gap-1.5'>
            <span aria-hidden='true' className='size-2.5 rounded-sm bg-chart-series-2' />
            {t('dev.style.chart.purchases')} <bdi className='num text-text-strong-950'>{COLUMNS[COLUMNS.length - 1]?.purchases}</bdi>
          </li>
        </ul>
        <div className='flex flex-col gap-1'>
          <svg viewBox={`0 0 ${W} ${H + 1}`} className='w-full' role='img' aria-label={t('dev.style.chart.columns')}>
            {[1, 2, 3].map((i) => (
              <line key={i} x1={0} x2={W} y1={H - i * 30} y2={H - i * 30} className='stroke-chart-grid' strokeWidth={1} />
            ))}
            <line x1={0} x2={W} y1={H} y2={H} className='stroke-chart-axis' strokeWidth={1} />
            {COLUMNS.map((c, i) => {
              // the first month on the start (right) side; in each month series 1 on the start side
              const centre = W - (i + 0.5) * step;
              return (
                <g key={i}>
                  <rect x={centre + 1} y={H - c.h1} width={9} height={c.h1} rx={2} className='fill-chart-series-1' />
                  <rect x={centre - 10} y={H - c.h2} width={9} height={c.h2} rx={2} className='fill-chart-series-2' />
                </g>
              );
            })}
          </svg>
          <ol className='grid grid-cols-6 text-center text-paragraph-xs text-text-sub-600'>
            {months.map((m) => (
              <li key={m}>{m}</li>
            ))}
          </ol>
        </div>
        <details className='text-paragraph-sm'>
          <summary className='cursor-pointer text-label-sm text-text-sub-600'>{t('dev.style.chart.table')}</summary>
          <table className='mt-2 w-full'>
            <thead>
              <tr className='text-text-sub-600'>
                <th scope='col' className='px-2 py-1 text-start font-normal'>{t('dev.style.chart.month')}</th>
                <th scope='col' className='px-2 py-1 text-start font-normal'>{t('dev.style.chart.sales')}</th>
                <th scope='col' className='px-2 py-1 text-start font-normal'>{t('dev.style.chart.purchases')}</th>
              </tr>
            </thead>
            <tbody>
              {COLUMNS.map((c, i) => (
                <tr key={i} className='border-t border-stroke-soft-200'>
                  <td className='px-2 py-1'>{months[i]}</td>
                  <td className='px-2 py-1'><bdi className='num'>{c.sales}</bdi></td>
                  <td className='px-2 py-1'><bdi className='num'>{c.purchases}</bdi></td>
                </tr>
              ))}
            </tbody>
          </table>
        </details>
      </figure>

      <figure className='flex flex-col gap-3'>
        <figcaption className='text-label-sm text-text-strong-950'>{t('dev.style.chart.ranked')}</figcaption>
        <ul className='flex flex-col gap-2'>
          {RANKED.map((r, i) => (
            <li key={i} className='flex flex-col gap-1'>
              <span className='flex justify-between text-paragraph-xs text-text-sub-600'>
                <span>{customers[i]}</span>
                <bdi className='num'>{r.value}</bdi>
              </span>
              {/* the bar grows from the start side */}
              <span aria-hidden='true' className={cn('block h-1.5 rounded-sm', RANK_FILL[i])} style={{ width: `${r.width}%` }} />
            </li>
          ))}
        </ul>
      </figure>
      <p className='text-paragraph-xs text-text-soft-400 lg:col-span-3'>{t('dev.style.chart.validator')}</p>
    </div>
  );
}

export function StyleGuide() {
  const { t } = useTranslation();
  const { theme, setTheme } = useTheme();
  const [params] = useSearchParams();

  // `?theme=dark` opens the page dark, for the screenshots; leaving puts the app back to light.
  const wanted = params.get('theme');
  React.useEffect(() => {
    if (wanted === 'dark' || wanted === 'light') setTheme(wanted);
  }, [wanted, setTheme]);
  React.useEffect(() => () => setTheme('light'), [setTheme]);

  const direction = ['product', 'character', 'world', 'moments', 'signature'];
  const refused = t('dev.style.refused.items', { returnObjects: true }) as string[];

  return (
    <main className='min-h-screen bg-bg-ground px-4 py-8 text-text-strong-950 md:px-8'>
      <header className='mx-auto mb-6 flex max-w-[1200px] flex-wrap items-end justify-between gap-4'>
        <div className='flex flex-col gap-1'>
          <h1 className='text-title-h5'>{t('dev.style.title')}</h1>
          <p className='max-w-[64ch] text-paragraph-sm text-text-sub-600'>{t('dev.style.intro')}</p>
        </div>
        <SegmentedControl.Root value={theme} onValueChange={(value) => setTheme(value as Theme)}>
          <SegmentedControl.List aria-label={t('dev.ui.theme')} className='w-48'>
            <SegmentedControl.Trigger value='light'>{t('dev.ui.light')}</SegmentedControl.Trigger>
            <SegmentedControl.Trigger value='dark'>{t('dev.ui.dark')}</SegmentedControl.Trigger>
          </SegmentedControl.List>
        </SegmentedControl.Root>
      </header>

      <div className='mx-auto flex max-w-[1200px] flex-col gap-4'>
        <Block id='direction' title={t('dev.style.direction.title')}>
          <dl className='grid grid-cols-1 gap-3 md:grid-cols-[auto_1fr] md:gap-x-6'>
            {direction.map((line) => (
              <React.Fragment key={line}>
                <dt className='text-label-sm text-text-sub-600'>{t(`dev.style.direction.${line}`)}</dt>
                <dd className='-mt-2 text-paragraph-sm text-text-strong-950 md:mt-0'>{t(`dev.style.direction.${line}_text`)}</dd>
              </React.Fragment>
            ))}
          </dl>
        </Block>

        <Block id='accents' title={t('dev.style.candidates.title')}>
          <div className='grid grid-cols-1 gap-4 md:grid-cols-2'>
            <AccentSample candidate='a' />
            <AccentSample candidate='b' />
          </div>
        </Block>

        <Block id='typefaces' title={t('dev.style.type.title')}>
          <div className='grid grid-cols-1 gap-4 lg:grid-cols-2'>
            <TypeSample candidate='a' />
            <TypeSample candidate='b' />
          </div>
        </Block>

        <Block id='meaning' title={t('dev.style.meaning.title')}>
          <ul className='flex flex-wrap gap-2'>
            {MEANINGS.map((m) => (
              <li key={m} className={cn('flex h-7 items-center gap-1.5 rounded-md px-2 text-label-xs', MEANING_ICON[m])}>
                {m === 'locked' ? (
                  <RiLockLine aria-hidden='true' className='size-4' />
                ) : (
                  <span aria-hidden='true' className={cn('size-2 rounded-full', MEANING_DOT[m])} />
                )}
                {t(`dev.style.meaning.${m}`)}
              </li>
            ))}
          </ul>
          <div id='ledger' className='flex flex-col gap-1 rounded-xl bg-bg-weak-50 p-3 text-paragraph-sm'>
            <p className='flex flex-wrap items-center gap-2 text-error-base'>
              <span className='text-label-sm'>{t('dev.style.ledger.difference')}</span>
              <bdi className='num'>30.25</bdi>
              <span>{t('dev.style.ledger.unbalanced')}</span>
            </p>
            <p className='flex flex-wrap items-center gap-2 text-text-sub-600'>
              <span className='text-label-sm'>{t('dev.style.ledger.difference')}</span>
              <bdi className='num'>0.00</bdi>
              <span>{t('dev.style.ledger.balanced')}</span>
            </p>
          </div>
          <p className='text-paragraph-xs text-text-soft-400'>{t('dev.style.meaning.note')}</p>
        </Block>

        <Block id='states' title={t('dev.style.states.title')}>
          <div className='flex flex-wrap items-center gap-3'>
            <Button.Root variant='neutral' mode='stroke' size='small'>{t('dev.style.states.default')}</Button.Root>
            <Button.Root variant='neutral' mode='stroke' size='small' className='bg-bg-weak-50'>{t('dev.style.states.hover')}</Button.Root>
            <Button.Root variant='neutral' mode='stroke' size='small' className='shadow-button-important-focus'>{t('dev.style.states.focus')}</Button.Root>
            <Button.Root variant='primary' mode='lighter' size='small'>{t('dev.style.states.selected')}</Button.Root>
            <Button.Root variant='primary' mode='filled' size='small' disabled>{t('dev.style.states.disabled')}</Button.Root>
          </div>
        </Block>

        <Block id='colours' title={t('dev.style.colours.title')}>
          <Swatches title={t('dev.style.colours.neutral')} tokens={NEUTRAL} />
          <Swatches title={t('dev.style.colours.surfaces')} tokens={SURFACES} />
          <Swatches title={t('dev.style.colours.strokes')} tokens={STROKES} />
          <Swatches title={t('dev.style.colours.texts')} tokens={TEXTS} />
          <Swatches title={t('dev.style.colours.accent_a')} tokens={ACCENT_STEPS.map((s) => `accent-a-${s}`)} />
          <Swatches title={t('dev.style.colours.accent_b')} tokens={ACCENT_STEPS.map((s) => `accent-b-${s}`)} />
          <Swatches title={t('dev.style.colours.meaning')} tokens={MEANINGS.flatMap((m) => MEANING_STEPS.map((s) => `${m}-${s}`))} />
          <Swatches title={t('dev.style.colours.chart')} tokens={CHART} />
          <Swatches title={t('dev.style.colours.focus')} tokens={['focus-ring']} />
        </Block>

        <Block id='type-scale' title={t('dev.style.scale.title')}>
          <ul className='flex flex-col divide-y divide-stroke-soft-200'>
            {TYPE_SCALE.map((n) => (
              <li key={n} className='flex flex-col gap-1 py-2 sm:flex-row sm:items-baseline sm:gap-6'>
                <span className='flex w-64 shrink-0 gap-2' dir='ltr'>
                  <code className='font-mono text-paragraph-xs text-text-soft-400'>{n}</code>
                  <TokenValue name={`--text-${n}`} />
                  <TokenValue name={`--text-${n}--line-height`} />
                </span>
                <span className={TYPE_CLASS[n]}>{t('dev.style.scale.sample')}</span>
              </li>
            ))}
          </ul>
        </Block>

        <div className='grid grid-cols-1 gap-4 lg:grid-cols-2'>
          <Block id='spacing' title={t('dev.style.spacing.title')}>
            <ul className='flex flex-col gap-1.5'>
              {SPACING.map((n) => (
                <li key={n} className='flex items-center gap-3'>
                  <code className='w-10 font-mono text-paragraph-xs text-text-soft-400' dir='ltr'>{n * 4}</code>
                  <span aria-hidden='true' className={cn('h-3 rounded-sm bg-bg-sub-300', SPACING_CLASS[n])} />
                </li>
              ))}
            </ul>
          </Block>
          <Block id='radius' title={t('dev.style.radius.title')}>
            <ul className='flex flex-wrap gap-4'>
              {RADIUS.map(([cls, kind]) => (
                <li key={cls} className='flex flex-col items-center gap-2'>
                  <span aria-hidden='true' className={cn('size-16 bg-bg-weak-50 ring-1 ring-inset ring-stroke-sub-300', cls)} />
                  <code className='font-mono text-paragraph-xs text-text-soft-400' dir='ltr'>{cls}</code>
                  <span className='text-paragraph-xs text-text-sub-600'>{t(`dev.style.radius.${kind}`)}</span>
                </li>
              ))}
            </ul>
          </Block>
          <Block id='shadow' title={t('dev.style.shadow.title')}>
            {/* the prototype's layers: the grey ground, a raised white panel, an inset tray, raised tiles */}
            <div className='flex flex-wrap gap-4 rounded-2xl bg-bg-ground p-4'>
              {SHADOWS.map((s) => (
                <div key={s} className={cn('flex h-20 w-32 items-end rounded-xl bg-bg-white-0 p-2 ring-1 ring-inset ring-stroke-soft-200', s)}>
                  <code className='font-mono text-paragraph-xs text-text-soft-400' dir='ltr'>{s}</code>
                </div>
              ))}
            </div>
          </Block>
          <Block id='density' title={t('dev.style.density.title')}>
            <dl className='grid grid-cols-[auto_1fr] gap-x-6 gap-y-2 text-paragraph-sm'>
              <dt className='text-text-sub-600'>{t('dev.style.density.row')}</dt>
              <dd className='flex gap-2' dir='ltr'><code className='font-mono text-paragraph-xs'>--spacing-table-row</code><TokenValue name='--spacing-table-row' /></dd>
              <dt className='text-text-sub-600'>{t('dev.style.density.cell')}</dt>
              <dd className='flex gap-2' dir='ltr'><code className='font-mono text-paragraph-xs'>--spacing-table-cell</code><TokenValue name='--spacing-table-cell' /></dd>
            </dl>
          </Block>
        </div>

        <Block id='charts' title={t('dev.style.chart.title')}>
          <Charts />
        </Block>

        <footer className='flex flex-col gap-2 rounded-2xl p-4 ring-1 ring-inset ring-stroke-soft-200' data-testid='refused'>
          <h2 className='text-label-md text-text-strong-950'>{t('dev.style.refused.title')}</h2>
          <ul className='flex flex-wrap gap-x-4 gap-y-1 text-paragraph-sm text-text-sub-600'>
            {refused.map((item) => (
              <li key={item}>{item}</li>
            ))}
          </ul>
        </footer>
      </div>
    </main>
  );
}
