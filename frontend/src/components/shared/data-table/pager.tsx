import { RiArrowLeftSLine, RiArrowRightSLine } from '@remixicon/react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import * as Pagination from '@/components/ui/pagination';
import * as Select from '@/components/ui/select';

// The pager under DataTable (R1 region 6, screens S1-08 point 4): rows per page, "1–25 من 30",
// previous and next with mirrored arrows, and the pages around the current one. It counts rows
// from `meta.total`; it never touches an amount.

export const PER_PAGE = [25, 50, 100] as const;

type PagerProps = {
  page: number;
  perPage: number;
  total: number;
  onPage: (page: number) => void;
  onPerPage: (perPage: number) => void;
};

/** The first, the last and the pages beside the current one, with a gap mark between runs. */
function shown(current: number, last: number): (number | 'gap')[] {
  const pages = [...new Set([1, current - 1, current, current + 1, last])].filter((n) => n >= 1 && n <= last).sort((a, b) => a - b);
  return pages.flatMap((n, i) => (i > 0 && n - pages[i - 1]! > 1 ? ['gap' as const, n] : [n]));
}

export function Pager({ page, perPage, total, onPage, onPerPage }: PagerProps) {
  const { t } = useTranslation();
  const labelId = useId();
  const last = Math.max(1, Math.ceil(total / perPage));
  const from = total === 0 ? 0 : (page - 1) * perPage + 1;
  const to = Math.min(page * perPage, total);

  return (
    <nav aria-label={t('table.pager')} className='flex flex-wrap items-center justify-between gap-3'>
      <div className='flex items-center gap-2 text-paragraph-sm text-text-sub-600'>
        <span id={labelId} className='max-sm:sr-only'>
          {t('table.perPage')}
        </span>
        <Select.Root value={String(perPage)} onValueChange={(value) => onPerPage(Number(value))} size='xsmall' variant='compact'>
          <Select.Trigger aria-labelledby={labelId}>
            <Select.Value />
          </Select.Trigger>
          <Select.Content>
            {PER_PAGE.map((n) => (
              <Select.Item key={n} value={String(n)}>
                <span className='num'>{n}</span>
              </Select.Item>
            ))}
          </Select.Content>
        </Select.Root>
        {/* A right-to-left sentence; ar.json isolates each figure left to right, so it reads "1–25 من 30". */}
        <span className='tabular-nums' aria-live='polite'>
          {t('table.range', { from, to, total })}
        </span>
      </div>
      <Pagination.Root variant='basic'>
        {/* Right to left: "previous" points right, "next" points left. */}
        <Pagination.NavButton aria-label={t('table.previous')} disabled={page <= 1} onClick={() => onPage(page - 1)}>
          <Pagination.NavIcon as={RiArrowRightSLine} />
        </Pagination.NavButton>
        {shown(page, last).map((n, i) =>
          n === 'gap' ? (
            <span key={`gap-${i}`} aria-hidden className='px-1 text-text-soft-400'>
              …
            </span>
          ) : (
            <Pagination.Item
              key={n}
              current={n === page}
              aria-current={n === page ? 'page' : undefined}
              aria-label={t('table.page', { page: n })}
              onClick={() => onPage(n)}
              className={n !== page && n !== 1 && n !== last ? 'max-sm:hidden' : undefined}
            >
              <span className='num'>{n}</span>
            </Pagination.Item>
          ),
        )}
        <Pagination.NavButton aria-label={t('table.next')} disabled={page >= last} onClick={() => onPage(page + 1)}>
          <Pagination.NavIcon as={RiArrowLeftSLine} />
        </Pagination.NavButton>
      </Pagination.Root>
    </nav>
  );
}
