import { RiAddLine, RiArrowDownSLine, RiCheckLine } from '@remixicon/react';
import { useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { useEffect, useId, useRef, useState, type KeyboardEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import * as Popover from '@/components/ui/popover';
import { api, ApiError } from '@/lib/api';
import { cn } from '@/utils/cn';

// EntityPicker (ui-prompts UI-4, R2 "find an account by code or name"): picks one record of a list
// endpoint, an account, a party, a cost center or a tax. It asks the server with `search=` once typing
// stops (C4), with the screen's fixed filters, 25 rows a page, and shows each row's code left to right
// beside its name. It opens on typing or Alt+Down; Up and Down move, Enter picks, Escape closes. It
// holds the picked record so the box shows its name; given only an id (an edit form, a reloaded
// filter), it reads `GET endpoint/{id}`. One of the 14 shared components.

export type Entity = { id: number | string };

export type EntityPickerProps<E extends Entity> = {
  /** The list endpoint of C4: '/api/v1/accounts'. */
  endpoint: string;
  /** Fixed filters sent with every search: { 'filter[postable]': '1' }. */
  params?: Record<string, string>;
  /** The picked record's id; null when none. */
  value: E['id'] | string | null;
  /** The record of `value` when the screen already holds it (a saved line's `account`), so no request is made. */
  selected?: E | null;
  /** The picked record, or null when the text was erased. */
  onChange: (entity: E | null) => void;
  /** The fields shown: the code (left to right) and the name. */
  display: { code: keyof E & string; name: keyof E & string };
  /** The screen's "عميل جديد": already translated; a link that carries its `returnTo`, or what the screen does (it keeps its form first). */
  createAction?: { label: string; to: string | (() => void) };
  /** Opens on mount as if this had been typed ('' opens the first page): a dialog whose only job is to pick. */
  initialSearch?: string;
  size?: 'medium' | 'small' | 'xsmall';
  /** Layout only (a width). */
  className?: string;
  id?: string;
  name?: string;
  placeholder?: string;
  disabled?: boolean;
  required?: boolean;
  'aria-label'?: string;
  'aria-describedby'?: string;
  'aria-invalid'?: true;
};

type ListAnswer<E> = { data: E[]; meta: { page: number; per_page: number; total: number } };

const SEARCH_WAIT = 300;
const PER_PAGE = 25;

const text = (entity: Entity, field: string) => String((entity as Record<string, unknown>)[field] ?? '');

export function EntityPicker<E extends Entity>({
  endpoint,
  params = {},
  value,
  selected,
  onChange,
  display,
  createAction,
  initialSearch,
  size = 'medium',
  className,
  placeholder,
  disabled,
  ...field
}: EntityPickerProps<E>) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const listId = useId();
  const anchor = useRef<HTMLDivElement>(null);
  const [open, setOpen] = useState(initialSearch !== undefined);
  // What was typed since the list opened; null shows the picked record's name.
  const [query, setQuery] = useState<string | null>(initialSearch || null);
  const [search, setSearch] = useState(initialSearch?.trim() ?? '');
  const [active, setActive] = useState(0);
  const [picked, setPicked] = useState<E | null>(null);
  // The listbox's name: the box's own label, read when the list opens.
  const [listName, setListName] = useState<string | undefined>(field['aria-label']);
  // An id from the address may be '' (no value) or anything: it is one path segment, never more.
  const id = value === null || value === '' ? null : String(value);

  // The search waits for typing to stop; until then the list shows "searching", never the rows of an
  // older text, so Enter cannot pick a row the new text would not find.
  useEffect(() => {
    if (query === null || query.trim() === search) return;
    const timer = setTimeout(() => setSearch(query.trim()), SEARCH_WAIT);
    return () => clearTimeout(timer);
  }, [query, search]);
  const settled = query === null || query.trim() === search;

  const list = useInfiniteQuery({
    queryKey: ['entity-picker', endpoint, params, search],
    queryFn: ({ pageParam }) => {
      const q = new URLSearchParams({ page: String(pageParam), per_page: String(PER_PAGE) });
      if (search) q.set('search', search);
      for (const [name, v] of Object.entries(params)) q.set(name, v);
      return api.get<ListAnswer<E>>(`${endpoint}?${q}`);
    },
    initialPageParam: 1,
    getNextPageParam: (last) => (last.meta.page * last.meta.per_page < last.meta.total ? last.meta.page + 1 : undefined),
    enabled: open && settled,
  });

  // The record of an id the picker did not pick itself and the screen did not give; a removed one says so in the box.
  const known = [picked, selected].find((entity) => entity && id !== null && String(entity.id) === id) ?? null;
  const own = known !== null;
  const one = useEntity<E>(endpoint, own ? null : id);
  const current = id === null ? null : (known ?? one.data?.data ?? null);
  const missing = id !== null && !own && one.isError;

  const rows = settled ? (list.data?.pages.flatMap((page) => page.data) ?? []) : [];
  const total = list.data?.pages.at(-1)?.meta.total ?? 0;
  const more = settled && list.hasNextPage;
  // The keyboard's rows: the records, then "عرض المزيد", then the screen's create action.
  const items: ('more' | 'create' | E)[] = [...rows, ...(more ? ['more' as const] : []), ...(createAction && settled && !list.isPending ? ['create' as const] : [])];
  const at = Math.min(active, items.length - 1);
  const optionId = (i: number) => `${listId}-${i}`;

  const show = (box: HTMLInputElement) => {
    setListName(field['aria-label'] ?? box.labels?.[0]?.textContent ?? undefined);
    if (open) return;
    setOpen(true);
    setActive(0);
    if (query === null) setSearch('');
  };
  const close = () => {
    setOpen(false);
    setQuery(null);
  };
  // Leaving the box (Tab, a click elsewhere) after erasing its text clears the value; Escape is a cancel.
  const leave = () => {
    if (query === '' && id !== null) onChange(null);
    close();
  };
  const pick = (entity: E) => {
    setPicked(entity);
    onChange(entity);
    close();
  };
  const choose = (item: 'more' | 'create' | E) => {
    if (item === 'more') {
      if (!list.isFetchingNextPage) void list.fetchNextPage();
    }
    else if (item === 'create') {
      close();
      if (typeof createAction!.to === 'function') createAction!.to();
      else void navigate(createAction!.to);
    }
    else pick(item);
  };

  const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      if (!open) return show(event.currentTarget);
      if (event.altKey) return;
      setActive(Math.max(0, Math.min(at + (event.key === 'ArrowDown' ? 1 : -1), items.length - 1)));
    } else if (event.key === 'Enter' && open) {
      // Inside a form, Enter on an open list picks and never submits.
      event.preventDefault();
      if (list.isError) void list.refetch();
      else if (items[at] !== undefined) choose(items[at]!);
    } else if (event.key === 'Escape' && open) {
      event.preventDefault();
      close();
    }
  };

  const status = !settled || list.isPending ? (
    <p role='status' className='px-2 py-2.5 text-paragraph-sm text-text-sub-600'>
      {t('picker.searching')}
    </p>
  ) : list.isError ? (
    <div role='alert' className='flex items-center justify-between gap-3 px-2 py-1.5 text-paragraph-sm text-text-sub-600'>
      <span>{(list.error instanceof ApiError && list.error.message) || t('picker.error')}</span>
      <Button.Root variant='neutral' mode='stroke' size='xsmall' onClick={() => void list.refetch()}>
        {t('state.retry')}
      </Button.Root>
    </div>
  ) : rows.length === 0 ? (
    <p role='status' className='px-2 py-2.5 text-paragraph-sm text-text-sub-600'>
      {search ? t('picker.noMatch', { search }) : t('picker.none')}
    </p>
  ) : null;

  // The chosen name, shown while nothing is typed, whose first letter is Latin.
  const latin = current && query === null && /^[^\p{L}]*\p{Script=Latin}/u.test(text(current, display.name));

  const rowClass = (i: number) =>
    cn('flex min-h-9 max-md:min-h-11 cursor-pointer items-center gap-3 rounded-lg px-2 py-1.5 text-paragraph-sm text-text-strong-950', i === at && 'bg-bg-weak-50');

  return (
    <Popover.Root open={open} onOpenChange={(next) => !next && leave()}>
      <Popover.Anchor ref={anchor} className={className}>
        <Input.Root size={size} hasError={field['aria-invalid'] ?? missing}>
          <Input.Wrapper>
            {current && query === null && (
              <Input.InlineAffix>
                <bdi dir='ltr' className='num whitespace-nowrap text-text-sub-600'>
                  {text(current, display.code)}
                </bdi>
              </Input.InlineAffix>
            )}
            <Input.Input
              {...field}
              role='combobox'
              autoComplete='off'
              aria-autocomplete='list'
              aria-expanded={open}
              aria-invalid={field['aria-invalid'] ?? (missing || undefined)}
              aria-controls={open && items.length > 0 ? listId : undefined}
              aria-activedescendant={open && items.length > 0 ? optionId(at) : undefined}
              disabled={disabled}
              placeholder={missing ? t('picker.missing') : (placeholder ?? t('picker.placeholder'))}
              value={query ?? (current ? text(current, display.name) : '')}
              onChange={(event) => {
                setQuery(event.target.value);
                setActive(0);
                show(event.target);
              }}
              onClick={(event) => show(event.currentTarget)}
              onKeyDown={onKeyDown}
              onBlur={leave}
              // A chosen Latin name reads from its first letter: cut in a narrow box, it loses its end, not its start.
              dir={latin ? 'ltr' : undefined}
              className={latin ? 'text-end' : undefined}
            />
            <Input.Icon as={RiArrowDownSLine} aria-hidden />
          </Input.Wrapper>
        </Input.Root>
      </Popover.Anchor>
      <Popover.Content
        unstyled
        showArrow={false}
        align='start'
        sideOffset={4}
        onOpenAutoFocus={(event) => event.preventDefault()}
        onEscapeKeyDown={(event) => {
          event.preventDefault();
          close();
        }}
        onCloseAutoFocus={(event) => event.preventDefault()}
        onInteractOutside={(event) => {
          if (anchor.current?.contains(event.target as Node)) event.preventDefault();
        }}
        // The box keeps the focus while the list is used with the mouse.
        onMouseDown={(event) => event.preventDefault()}
        className='w-(--radix-popover-trigger-width) min-w-72 max-w-[calc(100vw-24px)] overflow-hidden rounded-2xl bg-bg-white-0 p-2 shadow-regular-md ring-1 ring-inset ring-stroke-soft-200'
      >
        {status}
        {items.length > 0 && (
          <ul id={listId} role='listbox' aria-label={listName} className='max-h-72 overflow-y-auto'>
            {items.map((item, i) =>
              item === 'more' ? (
                <li key='more' id={optionId(i)} role='option' aria-selected={false} onClick={() => choose(item)} onMouseMove={() => setActive(i)} className={cn(rowClass(i), 'justify-center text-text-sub-600')}>
                  {list.isFetchingNextPage ? t('picker.searching') : t('picker.more', { shown: rows.length, total })}
                </li>
              ) : item === 'create' ? (
                <li key='create' id={optionId(i)} role='option' aria-selected={false} onClick={() => choose(item)} onMouseMove={() => setActive(i)} className={cn(rowClass(i), 'mt-1 text-primary-base')}>
                  <RiAddLine aria-hidden className='size-5 shrink-0' />
                  {createAction!.label}
                </li>
              ) : (
                <Row key={String(item.id)} id={optionId(i)} className={rowClass(i)} active={i === at} picked={current !== null && String(current.id) === String(item.id)}
                  code={text(item, display.code)} name={text(item, display.name)} onPick={() => pick(item)} onHover={() => setActive(i)} />
              ),
            )}
          </ul>
        )}
      </Popover.Content>
    </Popover.Root>
  );
}

/** One record by its id, as the picker reads it: a screen that needs a field of the picked record shares the picker's request. */
export const entityQuery = <E extends Entity>(endpoint: string, id: string | null) => ({
  queryKey: ['entity-picker', endpoint, 'one', id],
  queryFn: () => api.get<{ data: E }>(`${endpoint}/${encodeURIComponent(id!)}`),
});

export function useEntity<E extends Entity>(endpoint: string, id: string | null) {
  return useQuery({ ...entityQuery<E>(endpoint, id), enabled: id !== null });
}

function Row({ id, className, active, picked, code, name, onPick, onHover }: {
  id: string; className: string; active: boolean; picked: boolean; code: string; name: string; onPick: () => void; onHover: () => void;
}) {
  const ref = useRef<HTMLLIElement>(null);
  useEffect(() => {
    if (active) ref.current?.scrollIntoView({ block: 'nearest' });
  }, [active]);
  return (
    <li ref={ref} id={id} role='option' aria-selected={picked} onClick={onPick} onMouseMove={active ? undefined : onHover} className={className}>
      <bdi dir='ltr' className='num min-w-12 shrink-0 text-end text-text-sub-600'>
        {code}
      </bdi>{' '}
      <bdi className='min-w-0 flex-1 truncate'>{name}</bdi>
      {picked && <RiCheckLine aria-hidden className='size-5 shrink-0 text-primary-base' />}
    </li>
  );
}
