import { RiFilter3Line, RiSearchLine } from '@remixicon/react';
import { useEffect, useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { DateInput } from '@/components/shared/date-input';
import { EntityPicker, type Entity } from '@/components/shared/entity-picker';
import * as Button from '@/components/ui/button';
import * as Drawer from '@/components/ui/drawer';
import * as Input from '@/components/ui/input';
import * as Label from '@/components/ui/label';
import * as Select from '@/components/ui/select';
import * as Switch from '@/components/ui/switch';

// FilterBar (ui-prompts UI-4, conventions C4): the filters above a list. Each field writes its
// parameter into the page's address (`search`, `filter[…]`), so a filtered list can be reloaded and
// shared; DataTable reads the same parameters, asks the server and goes back to page 1. Search
// waits for typing to stop; a picker field (EntityPicker) writes the id it picks. "مسح التصفية"
// shows while a filter is set. On a phone the search stays and the other fields fold into one
// "تصفية" sheet. The bar filters nothing itself. One of the 14 shared components.

export type QuickRange = 'month' | 'period' | 'year';

export type FilterField =
  /** `search`; `label` is the field's placeholder and name, a translation key. The shell's `/` focuses it. */
  | { kind: 'search'; label: string }
  /**
   * `filter[name]`; "الكل" leaves it out. An option's `label` is a translation key; `text` is shown as it is (a user's name).
   * `keepAll`: "الكل" writes the parameter empty instead, for a screen whose own default is not "الكل" (S2-01's "نشط").
   * `param`: the address parameter in place of `filter[name]`, one the screen reads itself (S3-01's `kind`, which the sidebar's links set).
   * It names the page rather than narrowing it: not counted as a filter set, and kept by "مسح التصفية".
   */
  | { kind: 'select'; name: string; label: string; options: ({ value: string; label: string } | { value: string; text: string })[]; keepAll?: boolean; param?: string }
  /**
   * `filter[name_from]` and `filter[name_to]`, `YYYY-MM-DD`; the quick choices are the screen's dates (the shell's period and year).
   * `error`: the server's refusal of the range, shown under it.
   */
  | { kind: 'dateRange'; name: string; label: string; quick?: Partial<Record<QuickRange, { from: string; to: string }>>; error?: string }
  /** `filter[name]` with the picked record's id (a customer, a branch): an EntityPicker on the list endpoint. */
  | { kind: 'picker'; name: string; label: string; endpoint: string; params?: Record<string, string>; display: { code: string; name: string } }
  /** `filter[name]=1` while on. */
  | { kind: 'toggle'; name: string; label: string }
  /**
   * One date, `YYYY-MM-DD`, in the address parameter `param` itself (not a `filter[…]`: the screen hands it to
   * the server as the API names it, S2-01's `balance_date`). `fallback` shows while none is chosen.
   */
  | { kind: 'date'; param: string; label: string; fallback?: string };

const ALL = '__all';
const SEARCH_WAIT = 300;

/** The address parameters a field writes. */
function paramsOf(field: FilterField): string[] {
  if (field.kind === 'search') return ['search'];
  if (field.kind === 'dateRange') return [`filter[${field.name}_from]`, `filter[${field.name}_to]`];
  if (field.kind === 'date' || (field.kind === 'select' && field.param)) return [field.param!];
  return [`filter[${field.name}]`];
}

export function FilterBar({ fields }: { fields: FilterField[] }) {
  const { t } = useTranslation();
  const [address, setAddress] = useSearchParams();
  const [sheet, setSheet] = useState(false);
  const errorId = useId();
  const phoneError = fields.flatMap((field) => (field.kind === 'dateRange' && field.error ? [field.error] : []))[0];

  // Every write replaces the address, so typing and choosing leave no trail of history entries.
  // An empty value leaves the parameter out, unless it is named in `keep`.
  const write = (values: Record<string, string>, keep: string[] = []) =>
    setAddress(
      (current) => {
        const next = new URLSearchParams(current);
        for (const [name, value] of Object.entries(values)) {
          if (value || keep.includes(name)) next.set(name, value);
          else next.delete(name);
        }
        return next;
      },
      { replace: true },
    );

  const search = fields.find((field) => field.kind === 'search');
  const others = fields.filter((field) => field.kind !== 'search');
  // A select on its own address parameter names the page (S3-01's kind): it is neither counted nor cleared.
  const narrows = (field: FilterField) => !(field.kind === 'select' && field.param);
  const isSet = (field: FilterField) => narrows(field) && paramsOf(field).some((name) => address.get(name));
  const setCount = others.filter(isSet).length;
  const clear = () => write(Object.fromEntries(fields.filter(narrows).flatMap(paramsOf).map((name) => [name, ''])));
  const clearButton = fields.some(isSet) && (
    <Button.Root variant='neutral' mode='ghost' size='xsmall' onClick={clear}>
      {t('filters.clear')}
    </Button.Root>
  );

  const control = (field: FilterField, place: 'bar' | 'sheet') => {
    if (field.kind === 'select') {
      const param = paramsOf(field)[0]!;
      return (
        <Select.Root key={field.name} value={address.get(param) || ALL} onValueChange={(value) => write({ [param]: value === ALL ? '' : value }, field.keepAll ? [param] : [])} size='xsmall'>
          <Select.Trigger aria-label={t(field.label)} className='w-auto min-w-36 max-md:w-full'>
            <span className='text-text-soft-400'>{t(field.label)}:</span>
            <Select.Value />
          </Select.Trigger>
          <Select.Content>
            <Select.Item value={ALL}>{t('filters.all')}</Select.Item>
            {field.options.map((option) => (
              <Select.Item key={option.value} value={option.value}>
                {'text' in option ? option.text : t(option.label)}
              </Select.Item>
            ))}
          </Select.Content>
        </Select.Root>
      );
    }
    if (field.kind === 'dateRange') {
      const [from, to] = paramsOf(field) as [string, string];
      const group = (
        <div role='group' aria-label={t(field.label)} aria-describedby={field.error ? `${errorId}-${field.name}-${place}` : undefined} className='flex flex-wrap items-center gap-2'>
          {/* Two dates of ten figures each: a fixed width, so the bar keeps its row on a desktop. */}
          <div className='grid grid-cols-[1fr_auto_1fr] items-center gap-2 md:w-80 max-md:w-full'>
            <DateInput size='xsmall' aria-label={t('filters.from')} value={address.get(from) ?? ''} onChange={(value) => write({ [from]: value })} />
            <span aria-hidden className='text-text-soft-400'>
              –
            </span>
            <DateInput
              size='xsmall'
              aria-label={t('filters.to')}
              aria-invalid={field.error ? true : undefined}
              aria-describedby={field.error ? `${errorId}-${field.name}-${place}` : undefined}
              value={address.get(to) ?? ''} onChange={(value) => write({ [to]: value })} />
          </div>
          {field.quick && (
            <div className='flex flex-wrap items-center gap-1'>
              {(Object.keys(field.quick) as QuickRange[]).map((key) => (
                <Button.Root key={key} variant='neutral' mode='ghost' size='xsmall' onClick={() => write({ [from]: field.quick![key]!.from, [to]: field.quick![key]!.to })}>
                  {t(`filters.quick.${key}`)}
                </Button.Root>
              ))}
            </div>
          )}
        </div>
      );
      // One wrapper with or without the error, so a date being typed keeps its text when the refusal comes.
      return (
        <div key={field.name} className='flex flex-col gap-1'>
          {group}
          {field.error && <p id={`${errorId}-${field.name}-${place}`} role={place === 'bar' ? 'alert' : undefined} className='text-paragraph-xs text-error-base'>
            {field.error}
          </p>}
        </div>
      );
    }
    if (field.kind === 'picker') {
      const param = `filter[${field.name}]`;
      return (
        <EntityPicker<Entity & Record<string, unknown>>
          key={field.name}
          size='xsmall'
          aria-label={t(field.label)}
          placeholder={t(field.label)}
          endpoint={field.endpoint}
          params={field.params}
          display={field.display}
          value={address.get(param)}
          onChange={(entity) => write({ [param]: entity ? String(entity.id) : '' })}
          className='w-56 max-md:w-full'
        />
      );
    }
    if (field.kind === 'date') {
      // A date half typed writes nothing: the address keeps the last whole date, so the fallback does not replace the typing.
      return (
        <Label.Root key={field.param} className='flex items-center gap-2 whitespace-nowrap max-md:w-full'>
          <span className='text-text-soft-400'>{t(field.label)}:</span>
          <span className='w-32 max-md:flex-1'>
            <DateInput size='xsmall' aria-label={t(field.label)} value={address.get(field.param) || (field.fallback ?? '')} onChange={(value) => value && write({ [field.param]: value })} />
          </span>
        </Label.Root>
      );
    }
    if (field.kind === 'toggle') {
      const param = `filter[${field.name}]`;
      return (
        <Label.Root key={field.name} className='flex items-center gap-2 whitespace-nowrap'>
          <Switch.Root checked={address.get(param) === '1'} onCheckedChange={(on) => write({ [param]: on ? '1' : '' })} />
          {t(field.label)}
        </Label.Root>
      );
    }
    return null;
  };

  return (
    <div role='group' aria-label={t('filters.label')} className='flex flex-wrap items-center gap-2'>
      {search && <SearchField label={t(search.label)} value={address.get('search') ?? ''} onSearch={(value) => write({ search: value })} />}
      <div className='flex flex-wrap items-center gap-2 max-md:hidden'>
        {others.map((field) => control(field, 'bar'))}
        {clearButton}
      </div>
      {others.length > 0 && (
        <Drawer.Root open={sheet} onOpenChange={setSheet}>
          <Drawer.Trigger asChild>
            <Button.Root variant='neutral' mode='stroke' size='xsmall' className='md:hidden'>
              <Button.Icon as={RiFilter3Line} />
              {setCount > 0 ? t('filters.openCount', { count: setCount }) : t('filters.open')}
            </Button.Root>
          </Drawer.Trigger>
          <Drawer.Content aria-describedby={undefined}>
            <Drawer.Header>
              <Drawer.Title>{t('filters.label')}</Drawer.Title>
            </Drawer.Header>
            <Drawer.Body className='flex flex-col items-stretch gap-4 px-5'>{others.map((field) => control(field, 'sheet'))}</Drawer.Body>
            <Drawer.Footer className='justify-between'>
              {clearButton || <span />}
              <Drawer.Close asChild>
                <Button.Root variant='primary' mode='filled' size='small'>
                  {t('filters.done')}
                </Button.Root>
              </Drawer.Close>
            </Drawer.Footer>
          </Drawer.Content>
        </Drawer.Root>
      )}
      {/* On a phone the fields sit in the closed sheet: the refusal shows beside its button. */}
      {phoneError && (
        <p role='alert' className='w-full text-paragraph-xs text-error-base md:hidden'>
          {phoneError}
        </p>
      )}
    </div>
  );
}

/** The search box: writes `search` once typing has stopped; follows the address when it is cleared from elsewhere. */
function SearchField({ label, value, onSearch }: { label: string; value: string; onSearch: (value: string) => void }) {
  const [text, setText] = useState(value);
  const [seen, setSeen] = useState(value);
  // Follows the address only when it changed from elsewhere ("مسح التصفية", back): a write of our own
  // trimmed text leaves the box as typed, trailing space and all.
  if (seen !== value) {
    setSeen(value);
    if (value !== text.trim()) setText(value);
  }
  // The latest writer, so a parent's render does not restart the wait.
  const write = useRef(onSearch);
  useEffect(() => {
    write.current = onSearch;
  });
  useEffect(() => {
    if (text.trim() === value) return;
    const timer = setTimeout(() => write.current(text.trim()), SEARCH_WAIT);
    return () => clearTimeout(timer);
  }, [text, value]);

  return (
    <Input.Root size='xsmall' className='w-full sm:w-64 max-md:flex-1'>
      <Input.Wrapper>
        <Input.Icon as={RiSearchLine} />
        <Input.Input type='search' data-page-search aria-label={label} placeholder={label} value={text} onChange={(event) => setText(event.target.value)} />
      </Input.Wrapper>
    </Input.Root>
  );
}
