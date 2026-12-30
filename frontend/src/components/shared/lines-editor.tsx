import { RiAddLine, RiDeleteBinLine, RiErrorWarningFill, RiFileCopyLine, RiMore2Fill } from '@remixicon/react';
import { useEffect, useId, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { Controller, get, useFieldArray, useFormContext, useFormState, useWatch } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import * as Button from '@/components/ui/button';
import * as CompactButton from '@/components/ui/compact-button';
import * as Dropdown from '@/components/ui/dropdown';
import * as Hint from '@/components/ui/hint';
import * as Input from '@/components/ui/input';
import * as Select from '@/components/ui/select';
import * as Table from '@/components/ui/table';
import { formatMoney, type Money } from '@/lib/money';
import { cn } from '@/utils/cn';
import { valueAt } from './data-table/columns';
import { EntityPicker, type Entity } from './entity-picker';
import { usePhone } from './layout/form-page';
import { DecimalInput, MoneyInput, type Currency } from './money-input';

// LinesEditor (ui-prompts UI-4, R2 "a document form is usable from the keyboard"): the rows of a
// document inside the screen's React Hook Form. The screen gives the column list; each column is a
// layer-2 control or EntityPicker. Tab follows the visual order; Enter goes to the next editable cell,
// and in the last one of the last line adds a line and lands on its first editable cell; Up and Down go
// to the same cell of the line above or below unless a picker's list is open; Ctrl+Delete removes the
// line. A line's server error (`lines.2.debit`) shows on its cell. The editor calculates nothing: a
// read-only cell shows what the screen's `POST …/preview` returned (C6). On a phone each line is a card.
// One of the 14 shared components.

export type LineControl<Line> =
  /** Text; `ltr` for codes, numbers, rates and percentages, kept as typed strings. */
  | { type: 'text'; ltr?: boolean }
  /** A quantity: a decimal string, up to four decimals, with the phone's number keys. */
  | { type: 'decimal' }
  /** `strictPlaces`: at most the currency's decimal places (decision 95). */
  | { type: 'money'; currency: (line: Line) => Currency; strictPlaces?: boolean }
  /** `label`: a translation key. */
  | { type: 'select'; options: { value: string; label: string }[] }
  /**
   * The column's field holds the picked id (the key of its server error); `entity` names the line's field
   * that keeps the picked record, so the box shows it without a request and `visible` can read it.
   * `params` may read the line: the parties of that line's account (S2-06).
   */
  | { type: 'picker'; endpoint: string; params?: Record<string, string> | ((line: Line) => Record<string, string>); display: { code: string; name: string }; entity?: keyof Line & string };

export type LineColumn<Line> = {
  /** The line's field, and the last part of its server error key: `lines.{n}.{key}`. */
  key: string;
  /** Translation key. */
  header: string;
  control: LineControl<Line>;
  width?: 'xs' | 'sm' | 'md' | 'lg' | 'fill';
  /** Shows a value, never an input: what the preview returned. */
  readOnly?: boolean;
  /**
   * The column is shown when one line needs it; on the others its cell is "—" and Tab skips it. The
   * field keeps its value: what a line sends for a field it does not need is the screen's rule (S2-06).
   */
  visible?: (line: Line) => boolean;
  /**
   * In the table, drawn under the column before it, in that one's cell and header, on the lines that need
   * it: a box few lines have takes no width from the amounts (S2-06's partner). A phone card has its own field.
   */
  under?: boolean;
  /** A read-only cell's value when it is not the line's own field: the preview's answer for line `index`. */
  value?: (line: Line, index: number) => string | null | undefined;
};

export type LinesEditorProps<Line> = {
  /** The form's field array: 'lines'. */
  name: string;
  /** Translation key; names the table and the phone's card list. */
  caption: string;
  columns: LineColumn<Line>[];
  /** A new empty line; none, and no line is added (a return keeps the original's lines). */
  newLine?: () => Line;
  /** The fewest lines kept: "حذف السطر" and Ctrl+Delete stop there. */
  minLines?: number;
  /** The line menu's items; "تكرار السطر" only where lines may be added (`newLine`). */
  rowMenu?: ('duplicate' | 'delete')[];
  /**
   * The `errors` of the server's 422 (`ApiError.errors`), keyed `lines.{n}.{field}` from 0. Keep the same
   * object until the next answer: a new object is read as a new answer about the lines as they are now.
   */
  errors?: Record<string, string[]>;
  /** A booked document, a locked period, a read-only company: values only, no menu, no new line. */
  readOnly?: boolean;
  /** A key in a cell, before the editor's own keys; `preventDefault()` keeps it from them (S2-06's `=`). */
  onCellKeyDown?: (event: KeyboardEvent, index: number, key: string) => void;
};

const WIDTH: Record<NonNullable<LineColumn<unknown>['width']>, string> = {
  xs: 'w-24 min-w-24',
  sm: 'w-36 min-w-36',
  md: 'w-44 min-w-44',
  lg: 'w-56 min-w-56',
  fill: 'min-w-32',
};

type Line = Record<string, unknown>;

export function LinesEditor<L>({ name, caption, columns, newLine, minLines = 1, rowMenu = ['duplicate', 'delete'], errors, readOnly = false, onCellKeyDown }: LinesEditorProps<L>) {
  const { t } = useTranslation();
  const phone = usePhone();
  const id = useId();
  const root = useRef<HTMLDivElement>(null);
  const pending = useRef<[number, string | null] | null>(null);
  const { control, getValues, setValue } = useFormContext();
  const { fields, append, insert, remove } = useFieldArray({ control, name });
  const lines = (useWatch({ control, name }) as Line[] | undefined) ?? [];
  const formErrors = useFormState({ control, name }).errors;
  const cols = columns as unknown as LineColumn<Line>[];

  const needed = (column: LineColumn<Line>, line: Line | undefined) => !column.visible || (line !== undefined && column.visible(line));
  const shown = cols.filter((column) => !column.visible || lines.some((line) => needed(column, line)));
  // The table's columns, each with those drawn under it.
  const stacks = shown.reduce<LineColumn<Line>[][]>((all, column) => (column.under && all.length ? [...all.slice(0, -1), [...all.at(-1)!, column]] : [...all, [column]]), []);
  const editable = (index: number) => (readOnly ? [] : shown.filter((column) => !column.readOnly && needed(column, lines[index])).map((column) => column.key));
  const short = (column: LineColumn<Line>) => column.width === 'xs' || column.width === 'sm';
  const canRemove = !readOnly && fields.length > minLines;

  // The box of a cell: an input, or a select's button.
  const focusCell = (index: number, key: string | null) => {
    const line = fields[index];
    const cell = line && root.current?.querySelector(`[data-cell="${line.id}:${key ?? editable(index)[0]}"]`);
    cell?.querySelector<HTMLElement>('input, button')?.focus();
  };
  // A cell of a line not drawn yet is focused once it is.
  useEffect(() => {
    if (!pending.current) return;
    focusCell(...pending.current);
    pending.current = null;
  });

  const add = () => {
    if (!newLine) return;
    pending.current = [fields.length, null];
    append(newLine() as Line);
  };
  const duplicate = (index: number) => {
    // A copy is a new line: the saved line's id stays with the original.
    const copy = structuredClone(getValues(`${name}.${index}`) as Line);
    delete copy.id;
    pending.current = [index + 1, null];
    insert(index + 1, copy);
  };
  const drop = (index: number, key: string | null = null) => {
    if (!canRemove) return;
    const next = index < fields.length - 1 ? index : index - 1;
    pending.current = [next, key && editable(index + (next < index ? -1 : 1)).includes(key) ? key : null];
    remove(index);
  };

  // A cell is marked with its line's field-array id, so it is found again after lines move.
  const at = (target: EventTarget) => {
    const [line, key] = (target as HTMLElement).closest<HTMLElement>('[data-cell]')?.dataset.cell?.split(':') ?? [];
    const index = fields.findIndex((field) => field.id === line);
    return index < 0 || !key ? null : ([index, key] as const);
  };

  // Taken before a closed picker or select acts on them (a select opens on Enter and the arrows); an
  // open list keeps its keys.
  const onKeyDownCapture = (event: KeyboardEvent) => {
    const target = event.target as HTMLElement;
    const where = at(target);
    if (!where || target.getAttribute('aria-expanded') === 'true') return;
    const [index, key] = where;
    onCellKeyDown?.(event, index, key);
    if (event.defaultPrevented) return;
    const plain = !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey;
    if (event.key === 'Delete' && (event.ctrlKey || event.metaKey)) {
      event.preventDefault();
      drop(index, key);
    } else if (event.key === 'Enter' && plain) {
      // Never the form's implicit submit.
      event.preventDefault();
      event.stopPropagation();
      const keys = editable(index);
      const next = keys[keys.indexOf(key) + 1];
      if (next) focusCell(index, next);
      else if (index < fields.length - 1) focusCell(index + 1, null);
      else add();
    } else if ((event.key === 'ArrowUp' || event.key === 'ArrowDown') && plain && !phone) {
      event.preventDefault();
      event.stopPropagation();
      const to = event.key === 'ArrowDown' ? index + 1 : index - 1;
      if (editable(to).includes(key)) focusCell(to, key);
    }
  };

  // The server's errors name lines by their place when it answered; a line added, removed or copied
  // since does not move them onto another line. The lines' ids are kept from that answer.
  const [answered, setAnswered] = useState({ errors, ids: fields.map((field) => field.id) });
  if (answered.errors !== errors) setAnswered({ errors, ids: fields.map((field) => field.id) });

  const cellProps = (index: number, column: LineColumn<Line>) => {
    const path = `${name}.${index}.${column.key}`;
    const then = answered.ids.indexOf(fields[index]?.id ?? '');
    const error = (then < 0 ? undefined : answered.errors?.[`${name}.${then}.${column.key}`]?.[0]) ?? (get(formErrors, path) as { message?: string } | undefined)?.message;
    return { path, error, errorId: `${id}-${index}-${column.key}-error`, label: t('lines.cell', { header: t(column.header), n: index + 1 }) };
  };

  const cell = (index: number, column: LineColumn<Line>, size: 'small' | 'medium') => {
    const line = lines[index] ?? {};
    if (!needed(column, line)) return <Empty />;
    const { path, error, errorId, label } = cellProps(index, column);
    if (readOnly || column.readOnly) return <Shown column={column} line={line} value={column.value ? column.value(line, index) : valueAt(line, column.key)} />;
    return (
      <>
        <Controller
          name={path}
          control={control}
          render={({ field }) => (
            <Control
              column={column}
              line={line}
              size={size}
              value={field.value}
              onChange={field.onChange}
              onBlur={field.onBlur}
              onPick={(entity) => {
                const keep = column.control.type === 'picker' && column.control.entity;
                if (keep) setValue(`${name}.${index}.${keep}`, entity, { shouldDirty: true });
                // The picked row chosen again is no change: what depends on the cell stays.
                const id = entity?.id ?? null;
                if (id !== field.value) field.onChange(id);
              }}
              attributes={{ 'aria-label': label, 'aria-invalid': error ? true : undefined, 'aria-describedby': error ? errorId : undefined }}
            />
          )}
        />
        {error && (
          <Hint.Root id={errorId} hasError className='mt-1 whitespace-normal'>
            <Hint.Icon as={RiErrorWarningFill} aria-hidden />
            {error}
          </Hint.Root>
        )}
      </>
    );
  };

  const menu = (index: number) =>
    !readOnly && (
      <LineMenu
        label={t('lines.menu', { n: index + 1 })}
        onDuplicate={newLine && rowMenu.includes('duplicate') ? () => duplicate(index) : undefined}
        onDelete={rowMenu.includes('delete') && canRemove ? () => drop(index) : undefined}
      />
    );

  const addButton = newLine && !readOnly && (
    <div>
      <Button.Root type='button' variant='neutral' mode='ghost' size='small' onClick={add}>
        <Button.Icon as={RiAddLine} />
        {t('lines.add')}
      </Button.Root>
    </div>
  );

  if (phone) {
    return (
      <div ref={root} onKeyDownCapture={onKeyDownCapture} className='flex flex-col gap-3'>
        <ol aria-label={t(caption)} className='flex flex-col gap-3'>
          {fields.map((field, index) => (
            <li key={field.id} className='flex flex-col gap-3 rounded-2xl bg-bg-white-0 p-4 ring-1 ring-inset ring-stroke-soft-200'>
              <div className='flex items-center justify-between gap-2'>
                <span className='text-label-sm text-text-strong-950'>{t('lines.line', { n: index + 1 })}</span>
                {menu(index)}
              </div>
              {/* Short fields sit two to a row and keep their place ("—") so pairs line up; a wide one the line does not need is left off. */}
              <div className='grid grid-cols-2 gap-3'>
              {shown.filter((column) => short(column) || needed(column, lines[index])).map((column) => {
                return (
                  <div key={column.key} data-cell={`${field.id}:${column.key}`} className={cn('flex min-w-0 flex-col gap-1', !short(column) && 'col-span-2')}>
                    <span className='text-label-sm text-text-sub-600'>{t(column.header)}</span>
                    <div className='text-paragraph-sm text-text-strong-950'>{cell(index, column, 'medium')}</div>
                  </div>
                );
              })}
              </div>
            </li>
          ))}
        </ol>
        {addButton}
      </div>
    );
  }

  return (
    <div ref={root} className='flex min-w-0 flex-col gap-3'>
      <Table.Root aria-label={t(caption)}>
        <Table.Header>
          <tr>
            <Table.Head className='w-10 whitespace-nowrap'>#</Table.Head>
            {stacks.map((stack) => (
              <Table.Head key={stack[0]!.key} className={cn('whitespace-nowrap', WIDTH[stack[0]!.width ?? 'md'])}>
                {stack.map((column) => t(column.header)).join(t('lines.separator'))}
              </Table.Head>
            ))}
            {!readOnly && (
              // `relative` keeps the hidden name inside the table's scroll box.
              <Table.Head className='relative w-12'>
                <span className='sr-only'>{t('table.rowActions')}</span>
              </Table.Head>
            )}
          </tr>
        </Table.Header>
        <Table.Body spacing={4} onKeyDownCapture={onKeyDownCapture}>
          {fields.map((field, index) => (
            <Table.Row key={field.id}>
              <Table.Cell className={cn(cellClass, 'text-text-sub-600')}>
                <span dir='ltr' className='num inline-flex h-9 items-center'>
                  {index + 1}
                </span>
              </Table.Cell>
              {stacks.map(([column, ...under]) => (
                <Table.Cell key={column!.key} data-cell={`${field.id}:${column!.key}`} className={cellClass}>
                  {cell(index, column!, 'small')}
                  {under.filter((below) => needed(below, lines[index])).map((below) => (
                    <div key={below.key} data-cell={`${field.id}:${below.key}`} className='mt-1'>
                      {cell(index, below, 'small')}
                    </div>
                  ))}
                </Table.Cell>
              ))}
              {!readOnly && (
                <Table.Cell className={cellClass}>
                  <span className='inline-flex h-9 items-center'>{menu(index)}</span>
                </Table.Cell>
              )}
            </Table.Row>
          ))}
        </Table.Body>
      </Table.Root>
      {addButton}
    </div>
  );
}

// Rows of the table style (R1): a hairline under each, no hover tint on a row being typed in.
const cellClass = 'h-auto rounded-none border-b border-stroke-soft-200 py-1 align-top text-start whitespace-nowrap text-paragraph-sm text-text-strong-950 group-hover/row:bg-transparent';

function Empty() {
  return <span className='inline-flex h-9 items-center text-text-soft-400'>—</span>;
}

/** A read-only cell: an amount left to right with its currency's places, a picked record's code and name, or text. */
function Shown({ column, line, value }: { column: LineColumn<Line>; line: Line; value: unknown }) {
  const { t } = useTranslation();
  const { control } = column;
  const box = 'inline-flex min-h-9 items-center';
  if (control.type === 'picker') {
    const entity = control.entity ? (line[control.entity] as Line | null | undefined) : null;
    if (!entity) return <Empty />;
    return (
      <span className={cn(box, 'gap-2')}>
        <bdi dir='ltr' className='num text-text-sub-600'>
          {String(entity[control.display.code] ?? '')}
        </bdi>
        <bdi>{String(entity[control.display.name] ?? '')}</bdi>
      </span>
    );
  }
  if (value === null || value === undefined || value === '') return <Empty />;
  if (control.type === 'money') {
    // Only an amount is formatted; anything else is shown as it came.
    const amount = typeof value === 'string' && /^-?\d+(\.\d+)?$/.test(value);
    return (
      <span dir='ltr' className={cn(box, 'num')}>
        {amount ? formatMoney(value, control.currency(line).decimal_places) : String(value)}
      </span>
    );
  }
  if (control.type === 'select') {
    const option = control.options.find((o) => o.value === String(value));
    return <bdi className={box}>{option ? t(option.label) : String(value)}</bdi>;
  }
  const ltr = control.type === 'decimal' || (control.type === 'text' && control.ltr);
  return (
    <bdi dir={ltr ? 'ltr' : undefined} className={cn(box, ltr && 'num')}>
      {String(value)}
    </bdi>
  );
}

type ControlProps = {
  column: LineColumn<Line>;
  line: Line;
  size: 'small' | 'medium';
  value: unknown;
  onChange: (value: unknown) => void;
  onBlur: () => void;
  onPick: (entity: Entity | null) => void;
  attributes: { 'aria-label': string; 'aria-invalid': true | undefined; 'aria-describedby': string | undefined };
};

function Control({ column, line, size, value, onChange, onBlur, onPick, attributes }: ControlProps): ReactNode {
  const { t } = useTranslation();
  const { control } = column;
  if (control.type === 'money') {
    return <MoneyInput {...attributes} size={size} value={(value as Money | null) ?? ''} onChange={onChange} onBlur={onBlur} currency={control.currency(line)} strictPlaces={control.strictPlaces} />;
  }
  if (control.type === 'decimal') return <DecimalInput {...attributes} size={size} value={(value as string | null) ?? ''} onChange={onChange} onBlur={onBlur} />;
  if (control.type === 'picker') {
    const selected = control.entity ? ((line[control.entity] as Entity | null | undefined) ?? null) : null;
    return (
      <EntityPicker<Entity & Line>
        {...attributes}
        size={size}
        endpoint={control.endpoint}
        params={typeof control.params === 'function' ? control.params(line) : control.params}
        display={control.display}
        value={(value as Entity['id'] | null) ?? null}
        selected={selected as (Entity & Line) | null}
        onChange={onPick}
      />
    );
  }
  if (control.type === 'select') {
    return (
      <Select.Root size={size} hasError={attributes['aria-invalid']} value={(value as string | null) ?? ''} onValueChange={onChange}>
        <Select.Trigger {...attributes} onBlur={onBlur}>
          <Select.Value />
        </Select.Trigger>
        <Select.Content>
          {control.options.map((option) => (
            <Select.Item key={option.value} value={option.value}>
              {t(option.label)}
            </Select.Item>
          ))}
        </Select.Content>
      </Select.Root>
    );
  }
  return (
    <Input.Root size={size} hasError={attributes['aria-invalid']}>
      <Input.Wrapper>
        <Input.Input
          {...attributes}
          dir={control.ltr ? 'ltr' : undefined}
          className={cn(control.ltr && 'num text-end')}
          autoComplete='off'
          value={(value as string | null) ?? ''}
          onChange={(event) => onChange(event.target.value)}
          onBlur={onBlur}
        />
      </Input.Wrapper>
    </Input.Root>
  );
}

function LineMenu({ label, onDuplicate, onDelete }: { label: string; onDuplicate?: () => void; onDelete?: () => void }) {
  const { t } = useTranslation();
  if (!onDuplicate && !onDelete) return null;
  return (
    <Dropdown.Root>
      <Dropdown.Trigger asChild>
        <CompactButton.Root type='button' variant='ghost' size='large' aria-label={label}>
          <CompactButton.Icon as={RiMore2Fill} />
        </CompactButton.Root>
      </Dropdown.Trigger>
      <Dropdown.Content align='end' className='w-48'>
        {onDuplicate && (
          <Dropdown.Item onSelect={onDuplicate}>
            <Dropdown.ItemIcon as={RiFileCopyLine} />
            {t('lines.duplicate')}
          </Dropdown.Item>
        )}
        {onDelete && (
          <Dropdown.Item onSelect={onDelete} className='text-error-base'>
            <Dropdown.ItemIcon as={RiDeleteBinLine} className='text-error-base' />
            {t('lines.remove')}
          </Dropdown.Item>
        )}
      </Dropdown.Content>
    </Dropdown.Root>
  );
}
