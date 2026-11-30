import { fireEvent, render, screen, within } from '@testing-library/react';
import { ESLint } from 'eslint';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { ReactNode } from 'react';
import { FormProvider, useForm } from 'react-hook-form';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { Providers } from '@/app/providers';
import type { Money } from '@/lib/money';
import type { PickerAccount } from '@/test/mocks/pickers';
import { LinesEditor, type LineColumn } from './lines-editor';

// PK-00-P4-18: LinesEditor (ui-prompts UI-4). The rows of a document: the screen gives the columns,
// the editor adds a line from the keyboard, moves between cells with Tab and Enter, removes a line,
// shows a line's server error on its cell, and calculates nothing.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

type Line = {
  account_id: number | null;
  account: PickerAccount | null;
  partner_id: number | null;
  description: string;
  currency: string;
  debit: Money;
  credit: Money;
};

const ILS = { code: 'ILS', decimal_places: 2 };
const empty = (): Line => ({ account_id: null, account: null, partner_id: null, description: '', currency: 'ILS', debit: '', credit: '' });
const cash: Line = { ...empty(), account_id: 1101, account: { id: 1101, code: '1101', name_ar: 'الصندوق الرئيسي', is_control: false }, debit: '500.00' };
const customers: Line = { ...empty(), account_id: 1102, account: { id: 1102, code: '1102', name_ar: 'العملاء', is_control: true }, credit: '500.00' };

const columns: LineColumn<Line>[] = [
  { key: 'account_id', header: 'dev.components.lines.account', width: 'lg', control: { type: 'picker', endpoint: '/api/v1/dev/accounts', display: { code: 'code', name: 'name_ar' }, entity: 'account' } },
  { key: 'partner_id', header: 'dev.components.lines.partner', width: 'md', visible: (line) => line.account?.is_control === true, control: { type: 'picker', endpoint: '/api/v1/dev/partners', display: { code: 'code', name: 'name' } } },
  { key: 'description', header: 'dev.components.lines.description', width: 'fill', control: { type: 'text' } },
  { key: 'currency', header: 'dev.components.lines.currency', width: 'xs', control: { type: 'select', options: [{ value: 'ILS', label: 'ILS' }, { value: 'USD', label: 'USD' }] } },
  { key: 'debit', header: 'dev.components.lines.debit', width: 'sm', control: { type: 'money', currency: () => ILS } },
  { key: 'credit', header: 'dev.components.lines.credit', width: 'sm', control: { type: 'money', currency: () => ILS } },
  { key: 'base_debit', header: 'dev.components.lines.baseDebit', width: 'sm', readOnly: true, control: { type: 'money', currency: () => ILS }, value: (_line, index) => (index === 0 ? '500.0000' : null) },
];

function Form({ lines, errors, minLines, adds = true }: { lines: Line[]; errors?: Record<string, string[]>; minLines?: number; adds?: boolean }) {
  const form = useForm<{ lines: Line[] }>({ defaultValues: { lines } });
  return (
    <FormProvider {...form}>
      <form>
        <LinesEditor<Line> name='lines' caption='dev.components.lines.caption' columns={columns} newLine={adds ? empty : undefined} minLines={minLines} errors={errors} />
      </form>
    </FormProvider>
  );
}

function renderUi(ui: ReactNode) {
  const router = createMemoryRouter([{ path: '*', element: ui }], { initialEntries: ['/journal-entries/new'] });
  return render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
}

const cell = (header: string, n: number) => screen.getByRole(header === 'الحساب' ? 'combobox' : 'textbox', { name: `${header}، السطر ${n}` });
const rows = () => within(screen.getByRole('table', { name: 'سطور القيد' })).getAllByRole('row').slice(1);

afterEach(() => vi.unstubAllGlobals());

describe('LinesEditor', () => {
  it('adds a line with the keyboard and focuses its first cell', () => {
    renderUi(<Form lines={[empty(), empty()]} />);
    expect(rows()).toHaveLength(2);

    const last = cell('دائن', 2);
    last.focus();
    fireEvent.keyDown(last, { key: 'Enter' });

    expect(rows()).toHaveLength(3);
    expect(cell('الحساب', 3)).toHaveFocus();
  });

  it('moves between cells with Enter, and to the next line from its last cell', () => {
    renderUi(<Form lines={[empty(), empty()]} />);
    const description = cell('بيان السطر', 1);
    description.focus();
    fireEvent.keyDown(description, { key: 'Enter' });
    const currency = screen.getByRole('combobox', { name: 'العملة، السطر 1' });
    expect(currency).toHaveFocus();
    // A closed select moves on, it does not open.
    fireEvent.keyDown(currency, { key: 'Enter' });
    expect(currency).toHaveAttribute('aria-expanded', 'false');
    expect(cell('مدين', 1)).toHaveFocus();

    fireEvent.keyDown(cell('مدين', 1), { key: 'Enter' });
    fireEvent.keyDown(cell('دائن', 1), { key: 'Enter' });
    expect(cell('الحساب', 2)).toHaveFocus();
    expect(rows()).toHaveLength(2);
  });

  it('moves Up and Down to the same cell of the next line, and leaves an open picker alone', () => {
    renderUi(<Form lines={[empty(), empty(), empty()]} />);
    const debit = cell('مدين', 1);
    debit.focus();
    fireEvent.keyDown(debit, { key: 'ArrowDown' });
    expect(cell('مدين', 2)).toHaveFocus();
    fireEvent.keyDown(cell('مدين', 2), { key: 'ArrowUp' });
    expect(cell('مدين', 1)).toHaveFocus();

    const account = cell('الحساب', 1);
    account.focus();
    fireEvent.keyDown(account, { key: 'ArrowDown' });
    expect(cell('الحساب', 2)).toHaveFocus();
    fireEvent.keyDown(cell('الحساب', 2), { key: 'ArrowDown', altKey: true });
    expect(cell('الحساب', 2)).toHaveAttribute('aria-expanded', 'true');
    fireEvent.keyDown(cell('الحساب', 2), { key: 'ArrowDown' });
    expect(cell('الحساب', 2)).toHaveFocus();
  });

  it('shows the error of lines.2.debit on that cell', () => {
    renderUi(<Form lines={[cash, customers, empty()]} errors={{ 'lines.2.debit': ['أدخل مبلغاً في المدين أو الدائن'] }} />);

    const debit = cell('مدين', 3);
    expect(debit).toHaveAttribute('aria-invalid', 'true');
    expect(debit).toHaveAccessibleDescription('أدخل مبلغاً في المدين أو الدائن');
    expect(within(rows()[2]!).getByText('أدخل مبلغاً في المدين أو الدائن')).toBeInTheDocument();
    expect(cell('مدين', 1)).not.toHaveAttribute('aria-invalid');
    expect(cell('دائن', 3)).not.toHaveAttribute('aria-invalid');
  });

  it('keeps a server error on its own line after an earlier line is removed', () => {
    renderUi(<Form lines={[cash, customers, empty()]} errors={{ 'lines.2.debit': ['أدخل مبلغاً في المدين أو الدائن'] }} />);
    const first = cell('بيان السطر', 1);
    first.focus();
    fireEvent.keyDown(first, { key: 'Delete', ctrlKey: true });
    expect(cell('مدين', 2)).toHaveAttribute('aria-invalid', 'true');
    expect(cell('مدين', 1)).not.toHaveAttribute('aria-invalid');
    expect(screen.getAllByText('أدخل مبلغاً في المدين أو الدائن')).toHaveLength(1);
  });

  it('offers no "تكرار السطر" and adds no line where lines may not be added', async () => {
    renderUi(<Form lines={[cash, customers]} adds={false} />);
    expect(screen.queryByRole('button', { name: 'إضافة سطر' })).not.toBeInTheDocument();
    const last = cell('دائن', 2);
    last.focus();
    fireEvent.keyDown(last, { key: 'Enter' });
    expect(rows()).toHaveLength(2);
    fireEvent.pointerDown(screen.getByRole('button', { name: 'إجراءات السطر 1' }), { button: 0, ctrlKey: false });
    await screen.findByRole('menuitem', { name: 'حذف السطر' });
    expect(screen.queryByRole('menuitem', { name: 'تكرار السطر' })).not.toBeInTheDocument();
  });

  it('removes a line with Ctrl+Delete and from its menu, never under minLines', () => {
    renderUi(<Form lines={[cash, customers, empty()]} />);
    const description = cell('بيان السطر', 2);
    description.focus();
    fireEvent.keyDown(description, { key: 'Delete', ctrlKey: true });
    expect(rows()).toHaveLength(2);
    expect(cell('بيان السطر', 2)).toHaveFocus();

    fireEvent.keyDown(cell('بيان السطر', 2), { key: 'Delete', ctrlKey: true });
    expect(rows()).toHaveLength(1);
    fireEvent.keyDown(cell('بيان السطر', 1), { key: 'Delete', ctrlKey: true });
    expect(rows()).toHaveLength(1);
  });

  it('duplicates a line under it from the line menu', async () => {
    renderUi(<Form lines={[cash, customers]} />);
    fireEvent.pointerDown(screen.getByRole('button', { name: 'إجراءات السطر 1' }), { button: 0, ctrlKey: false });
    fireEvent.click(await screen.findByRole('menuitem', { name: 'تكرار السطر' }));
    expect(rows()).toHaveLength(3);
    expect(cell('مدين', 2)).toHaveValue('500.00');
    expect(cell('الحساب', 2)).toHaveValue('الصندوق الرئيسي');
  });

  it('hides "حذف السطر" on the last line kept by minLines', async () => {
    renderUi(<Form lines={[cash]} />);
    fireEvent.pointerDown(screen.getByRole('button', { name: 'إجراءات السطر 1' }), { button: 0, ctrlKey: false });
    await screen.findByRole('menuitem', { name: 'تكرار السطر' });
    expect(screen.queryByRole('menuitem', { name: 'حذف السطر' })).not.toBeInTheDocument();
  });

  it('shows a column only when a line needs it, and "—" on the lines that do not', () => {
    const { unmount } = renderUi(<Form lines={[cash, empty()]} />);
    expect(screen.queryByRole('columnheader', { name: 'العميل / المورد' })).not.toBeInTheDocument();
    unmount();

    renderUi(<Form lines={[cash, customers]} />);
    expect(screen.getByRole('columnheader', { name: 'العميل / المورد' })).toBeInTheDocument();
    expect(screen.getByRole('combobox', { name: 'العميل / المورد، السطر 2' })).toBeInTheDocument();
    expect(screen.queryByRole('combobox', { name: 'العميل / المورد، السطر 1' })).not.toBeInTheDocument();
  });

  it('shows a read-only cell as the preview gave it, and "—" when it gave nothing', () => {
    renderUi(<Form lines={[cash, customers]} />);
    expect(within(rows()[0]!).getByText('500.00')).toHaveAttribute('dir', 'ltr');
    expect(within(rows()[1]!).getByText('—')).toBeInTheDocument();
  });

  it('shows each line as a card on a phone, leaving off a wide field the line does not need', () => {
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: true, media: query, addEventListener() {}, removeEventListener() {} }));
    renderUi(<Form lines={[cash, customers]} />);
    const cards = within(screen.getByRole('list', { name: 'سطور القيد' })).getAllByRole('listitem');
    expect(cards).toHaveLength(2);
    expect(screen.queryByRole('table')).not.toBeInTheDocument();
    expect(within(cards[0]!).queryByText('العميل / المورد')).not.toBeInTheDocument();
    expect(screen.getByRole('combobox', { name: 'العميل / المورد، السطر 2' })).toBeInTheDocument();

    const description = cell('بيان السطر', 1);
    description.focus();
    fireEvent.keyDown(description, { key: 'Enter' });
    expect(screen.getByRole('combobox', { name: 'العملة، السطر 1' })).toHaveFocus();
  });

  it('holds no arithmetic', async () => {
    const file = join(__dirname, 'lines-editor.tsx');
    const [result] = await new ESLint({ cwd: process.cwd() }).lintFiles([file]);
    expect(result!.messages.filter((m) => m.ruleId === 'project/no-money-arithmetic')).toEqual([]);
    // Nothing in the file turns a value into a number or rounds one.
    expect(readFileSync(file, 'utf8')).not.toMatch(/parseFloat|parseInt|Number\(|Math\.|BigInt\(/);
  });
});
