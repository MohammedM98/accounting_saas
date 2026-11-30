import type { ReactNode } from 'react';
import * as Badge from '@/components/ui/badge';
import * as Checkbox from '@/components/ui/checkbox';
import * as Hint from '@/components/ui/hint';
import * as Input from '@/components/ui/input';
import * as Label from '@/components/ui/label';
import * as Select from '@/components/ui/select';
import * as Table from '@/components/ui/table';
import { formatDate } from '@/lib/date';
import { formatMoney, type Money } from '@/lib/money';
import { cn } from '@/utils/cn';

// Placeholder pieces of the foundation dev pages, drawn from the base components until the shared
// components that own them exist: the table (`DataTable`, PK-00-P4-15 and -16) and the status word
// (`StatusBadge`, PK-00-P4-13). They show the foundation's regions filled; they are not those
// components and no screen uses them.

export type PlaceholderColumn<Row> = {
  key: string;
  header: string;
  type: 'text' | 'code' | 'date' | 'money' | 'status';
  value: (row: Row) => string | Money | null | ReactNode;
  width?: string;
};

/** An amount with its currency's two places, from the API's string; an empty amount is "—". */
export function Amount({ value }: { value: Money | null }) {
  if (value === null) return <span className='text-text-soft-400'>—</span>;
  return <span className='num'>{formatMoney(value, 2)}</span>;
}

function Cell<Row>({ column, row }: { column: PlaceholderColumn<Row>; row: Row }) {
  const value = column.value(row);
  if (value === null || value === undefined) return <span className='text-text-soft-400'>—</span>;
  if (column.type === 'money') return <Amount value={value as Money} />;
  if (column.type === 'date') return <span className='num'>{formatDate(value as string)}</span>;
  if (column.type === 'code') return <span className='num text-text-strong-950'>{value}</span>;
  if (column.type === 'text') return <bdi className='text-text-strong-950'>{value}</bdi>;
  return value;
}

type PlaceholderTableProps<Row extends { id: number }> = {
  caption: string;
  columns: PlaceholderColumn<Row>[];
  rows: Row[];
  /** A list's selection; a report gives none and has no checkbox column. */
  selection?: { selected: Set<number>; onChange: (next: Set<number>) => void; rowLabel: (row: Row) => string; allLabel: string };
  /** The API's totals, under the ledger's double rule. */
  totals?: { label: string; values: Record<string, Money> };
  /** A row drawn as an opening or closing balance. */
  emphasis?: (row: Row) => boolean;
  rowEnd?: (row: Row) => ReactNode;
  rowEndHeader?: string;
};

// Rows of 44 px with a hairline under each (R1, region 4).
const row_ = 'h-11 rounded-none border-b border-stroke-soft-200';

export function PlaceholderTable<Row extends { id: number }>({ caption, columns, rows, selection, totals, emphasis, rowEnd, rowEndHeader }: PlaceholderTableProps<Row>) {
  const all = selection && rows.every((row) => selection.selected.has(row.id));
  const some = selection && !all && rows.some((row) => selection.selected.has(row.id));
  const toggle = (id: number) => {
    if (!selection) return;
    const next = new Set(selection.selected);
    if (next.has(id)) next.delete(id);
    else next.add(id);
    selection.onChange(next);
  };

  return (
    <Table.Root aria-label={caption}>
      <Table.Header>
        <tr>
          {selection && (
            <Table.Head className='w-10'>
              <Checkbox.Root
                aria-label={selection.allLabel}
                checked={all ? true : some ? 'indeterminate' : false}
                onCheckedChange={() => selection.onChange(all ? new Set() : new Set(rows.map((row) => row.id)))}
              />
            </Table.Head>
          )}
          {columns.map((column) => (
            <Table.Head key={column.key} style={column.width ? { width: column.width } : undefined} className='whitespace-nowrap'>
              {column.header}
            </Table.Head>
          ))}
          {rowEnd && (
            <Table.Head className='relative w-12'>
              <span className='sr-only'>{rowEndHeader}</span>
            </Table.Head>
          )}
        </tr>
      </Table.Header>
      <Table.Body spacing={4}>
        {rows.map((row) => {
          const ticked = selection?.selected.has(row.id) ?? false;
          return (
            <Table.Row key={row.id} aria-selected={selection ? ticked : undefined} className='group/row'>
              {selection && (
                <Table.Cell
                  className={cn(
                    row_,
                    'relative',
                    ticked && 'bg-primary-alpha-10 before:absolute before:inset-y-1 before:start-0 before:w-0.5 before:rounded-full before:bg-primary-base',
                  )}
                >
                  <Checkbox.Root aria-label={selection.rowLabel(row)} checked={ticked} onCheckedChange={() => toggle(row.id)} />
                </Table.Cell>
              )}
              {columns.map((column) => (
                <Table.Cell
                  key={column.key}
                  className={cn(
                    row_,
                    'whitespace-nowrap text-paragraph-sm text-text-sub-600',
                    ticked && 'bg-primary-alpha-10',
                    emphasis?.(row) && 'bg-bg-weak-50 text-label-sm text-text-strong-950',
                  )}
                >
                  <Cell column={column} row={row} />
                </Table.Cell>
              ))}
              {rowEnd && <Table.Cell className={cn(row_, ticked && 'bg-primary-alpha-10')}>{rowEnd(row)}</Table.Cell>}
            </Table.Row>
          );
        })}
      </Table.Body>
      {totals && (
        <tfoot>
          <tr className='border-t-[3px] border-double border-stroke-sub-300'>
            {selection && <td />}
            {columns.map((column, index) => (
              <td key={column.key} className='h-11 px-3 text-label-sm whitespace-nowrap text-text-strong-950'>
                {index === 0 ? totals.label : totals.values[column.key] !== undefined && <Amount value={totals.values[column.key]!} />}
              </td>
            ))}
            {rowEnd && <td />}
          </tr>
        </tfoot>
      )}
    </Table.Root>
  );
}

const STATUS_COLOR = {
  draft: 'gray',
  approved: 'blue',
  partially_paid: 'orange',
  paid: 'green',
  cancelled: 'red',
  posted: 'green',
  reversed: 'orange',
  active: 'green',
  inactive: 'gray',
  // PK-00-P4-11: the incoming cheque (S3-17) and the fiscal period (S2-04).
  in_hand: 'blue',
  deposited: 'orange',
  collected: 'green',
  bounced: 'red',
  open: 'green',
  locked: 'gray',
} as const;

/** The document state with its word, never colour alone. */
export function StatusWord({ status, label }: { status: keyof typeof STATUS_COLOR; label: string }) {
  return (
    <Badge.Root variant='lighter' size='medium' color={STATUS_COLOR[status]}>
      {label}
    </Badge.Root>
  );
}

// PK-00-P4-10: fields and the totals panel, until `FormField`, `MoneyInput`, `DateInput`
// (PK-00-P4-14) and `TotalsPanel` (PK-00-P4-1x) exist.

type FieldProps = {
  id: string;
  label: string;
  defaultValue?: string;
  hint?: string;
  error?: string;
  /** Email, phone, codes, numbers and dates read left to right. */
  ltr?: boolean;
  type?: 'text' | 'email' | 'tel' | 'password';
  disabled?: boolean;
  className?: string;
};

/** Label, input, hint or the server's error beside it, linked for a screen reader. */
export function TextField({ id, label, defaultValue, hint, error, ltr = false, type = 'text', disabled, className }: FieldProps) {
  const note = error ?? hint;
  return (
    <div className={cn('flex min-w-0 flex-col gap-1', className)}>
      <Label.Root htmlFor={id}>{label}</Label.Root>
      <Input.Root hasError={Boolean(error)}>
        <Input.Wrapper>
          <Input.Input
            id={id}
            type={type}
            dir={ltr ? 'ltr' : undefined}
            defaultValue={defaultValue}
            disabled={disabled}
            aria-invalid={error ? true : undefined}
            aria-describedby={note ? `${id}-note` : undefined}
            className={ltr ? 'text-end' : undefined}
          />
        </Input.Wrapper>
      </Input.Root>
      {note && (
        <Hint.Root id={`${id}-note`} hasError={Boolean(error)}>
          {note}
        </Hint.Root>
      )}
    </div>
  );
}

export function ChoiceField({ id, label, defaultValue, options, hint, disabled, className }: { id: string; label: string; defaultValue: string; options: [string, string][]; hint?: string; disabled?: boolean; className?: string }) {
  return (
    <div className={cn('flex min-w-0 flex-col gap-1', className)}>
      <Label.Root htmlFor={id}>{label}</Label.Root>
      <Select.Root defaultValue={defaultValue} disabled={disabled}>
        <Select.Trigger id={id} aria-describedby={hint ? `${id}-note` : undefined}>
          <Select.Value />
        </Select.Trigger>
        <Select.Content>
          {options.map(([key, text]) => (
            <Select.Item key={key} value={key}>
              {text}
            </Select.Item>
          ))}
        </Select.Content>
      </Select.Root>
      {hint && <Hint.Root id={`${id}-note`}>{hint}</Hint.Root>}
    </div>
  );
}

/**
 * The totals of a document, as the server's preview or the document's head gives them: the two
 * totals, then the difference under the ledger's double rule, quiet at zero and in the error colour
 * with its word when not.
 */
export function PlaceholderTotals({ rows, difference, label, unbalanced, stale }: { rows: [string, Money][]; difference?: { label: string; value: Money; zero: boolean }; label: string; unbalanced: string; stale?: ReactNode }) {
  return (
    <dl aria-label={label} className='flex flex-col gap-2 rounded-xl bg-bg-weak-50 p-4 ring-1 ring-stroke-soft-200 ring-inset'>
      {rows.map(([name, value]) => (
        <div key={name} className='flex items-baseline justify-between gap-4'>
          <dt className='text-paragraph-sm text-text-sub-600'>{name}</dt>
          <dd dir='ltr' className='text-label-sm text-text-strong-950'>
            <Amount value={value} />
          </dd>
        </div>
      ))}
      {difference && (
        <div className='mt-1 flex items-baseline justify-between gap-4 border-t-[3px] border-double border-stroke-sub-300 pt-2.5'>
          <dt className={cn('text-label-sm', difference.zero ? 'text-text-sub-600' : 'text-error-base')}>
            {difference.label}
            {!difference.zero && <span> · {unbalanced}</span>}
          </dt>
          <dd dir='ltr' className={cn('text-label-sm', difference.zero ? 'text-text-sub-600' : 'text-error-base')}>
            <Amount value={difference.value} />
          </dd>
        </div>
      )}
      {stale}
    </dl>
  );
}
