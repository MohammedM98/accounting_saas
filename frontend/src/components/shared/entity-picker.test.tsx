import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { useState, type ReactNode } from 'react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, describe, expect, it, vi } from 'vitest';
import { Providers } from '@/app/providers';
import { server } from '@/test/setup';
import { EntityPicker } from './entity-picker';

// PK-00-P4-17: EntityPicker (ui-prompts UI-4, R2 "find an account by code or name"). It asks the
// list endpoint with `search=` once typing stops, with the screen's fixed filters, and shows code
// (left to right) and name; opens by typing or Alt+Down, Enter picks, Escape closes.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

type Account = { id: number; code: string; name_ar: string };
const accounts: Account[] = [
  { id: 1101, code: '1101', name_ar: 'الصندوق الرئيسي' },
  { id: 1103, code: '1103', name_ar: 'شيكات في الصندوق' },
  { id: 1111, code: '1111', name_ar: 'بنك فلسطين - دولار' },
  { id: 1121, code: '1121', name_ar: 'العملاء' },
  ...Array.from({ length: 30 }, (_, i) => ({ id: 5201 + i, code: String(5201 + i), name_ar: `مصروف ${i + 1}` })),
];

/** The accounts endpoint as the server answers it (C4): search by code or name, paged by 25. */
function accountsEndpoint(asked: URLSearchParams[] = []) {
  return [
    http.get('*/api/v1/accounts', ({ request }) => {
      const q = new URL(request.url).searchParams;
      asked.push(q);
      const search = q.get('search') ?? '';
      const found = accounts.filter((a) => !search || a.code.startsWith(search) || a.name_ar.includes(search));
      const page = Number(q.get('page') ?? 1);
      const per = Number(q.get('per_page') ?? 25);
      return HttpResponse.json({ data: found.slice((page - 1) * per, page * per), meta: { page, per_page: per, total: found.length } });
    }),
    http.get('*/api/v1/accounts/:id', ({ params }) => {
      const found = accounts.find((a) => String(a.id) === params.id);
      return found ? HttpResponse.json({ data: found }) : HttpResponse.json({ message: '' }, { status: 404 });
    }),
  ];
}

function renderUi(ui: ReactNode) {
  const router = createMemoryRouter([{ path: '*', element: ui }], { initialEntries: ['/journal-entries/new'] });
  return render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
}

/** A form's field: holds the id, as React Hook Form would. */
function Field({ onPick, initial = null, createAction }: { onPick?: (a: Account | null) => void; initial?: number | null; createAction?: { label: string; to: string | (() => void) } }) {
  const [value, setValue] = useState<number | null>(initial);
  return (
    <EntityPicker<Account>
      aria-label='الحساب'
      endpoint='/api/v1/accounts'
      params={{ 'filter[postable]': '1' }}
      display={{ code: 'code', name: 'name_ar' }}
      value={value}
      onChange={(account) => {
        setValue(account?.id ?? null);
        onPick?.(account);
      }}
      createAction={createAction}
    />
  );
}

const box = () => screen.getByRole('combobox', { name: 'الحساب' });

describe('EntityPicker', () => {
  it('finds 1101 by code and الصندوق by name through search=', async () => {
    const asked: URLSearchParams[] = [];
    server.use(...accountsEndpoint(asked));
    renderUi(<Field />);

    // Typing opens the list; the server is asked once typing stops, with the fixed filter.
    fireEvent.change(box(), { target: { value: '11' } });
    fireEvent.change(box(), { target: { value: '1101' } });
    expect(box()).toHaveAttribute('aria-expanded', 'true');
    const byCode = await screen.findByRole('option', { name: '1101 الصندوق الرئيسي' });
    expect(asked.at(-1)?.get('search')).toBe('1101');
    expect(asked.at(-1)?.get('filter[postable]')).toBe('1');
    expect(asked.some((q) => q.get('search') === '11')).toBe(false);
    // The code reads left to right inside the Arabic row.
    expect(within(byCode).getByText('1101')).toHaveAttribute('dir', 'ltr');
    expect(screen.getAllByRole('option')).toHaveLength(1);

    // The same box finds by name.
    fireEvent.change(box(), { target: { value: 'الصندوق' } });
    await waitFor(() => expect(asked.at(-1)?.get('search')).toBe('الصندوق'));
    await waitFor(() => expect(screen.getAllByRole('option').map((o) => o.textContent)).toEqual(['1101 الصندوق الرئيسي', '1103 شيكات في الصندوق']));
  });

  it('works by keyboard alone', async () => {
    server.use(...accountsEndpoint());
    const onPick = vi.fn();
    renderUi(<Field onPick={onPick} />);

    // Alt+Down opens the first page, with no search; the first row is active.
    fireEvent.keyDown(box(), { key: 'ArrowDown', altKey: true });
    await screen.findByRole('option', { name: '1101 الصندوق الرئيسي' });
    const active = () => document.getElementById(box().getAttribute('aria-activedescendant') ?? '');
    expect(active()).toHaveAccessibleName('1101 الصندوق الرئيسي');

    // Down and Up move the active row; Enter picks it and closes.
    fireEvent.keyDown(box(), { key: 'ArrowDown' });
    fireEvent.keyDown(box(), { key: 'ArrowDown' });
    fireEvent.keyDown(box(), { key: 'ArrowUp' });
    expect(active()).toHaveAccessibleName('1103 شيكات في الصندوق');
    fireEvent.keyDown(box(), { key: 'Enter' });
    expect(onPick).toHaveBeenLastCalledWith(accounts[1]);
    expect(box()).toHaveAttribute('aria-expanded', 'false');
    expect(box()).toHaveValue('شيكات في الصندوق');
    expect(screen.getByText('1103')).toHaveAttribute('dir', 'ltr');

    // Typing then Escape closes and keeps the picked account.
    fireEvent.change(box(), { target: { value: 'بنك' } });
    await screen.findByRole('option', { name: '1111 بنك فلسطين - دولار' });
    fireEvent.keyDown(box(), { key: 'Escape' });
    expect(box()).toHaveAttribute('aria-expanded', 'false');
    expect(box()).toHaveValue('شيكات في الصندوق');
    expect(onPick).toHaveBeenCalledTimes(1);

    // The list pages: the last row loads the next 25 from the server.
    fireEvent.keyDown(box(), { key: 'ArrowDown', altKey: true });
    await screen.findByRole('option', { name: '1101 الصندوق الرئيسي' });
    expect(screen.getAllByRole('option', { name: /^\d{4} / })).toHaveLength(25);
    for (let i = 0; i < 25; i++) fireEvent.keyDown(box(), { key: 'ArrowDown' });
    expect(active()).toHaveAccessibleName('عرض المزيد (25 من 34)');
    fireEvent.keyDown(box(), { key: 'Enter' });
    await waitFor(() => expect(screen.getAllByRole('option', { name: /^\d{4} / })).toHaveLength(34));
    expect(active()).toHaveAccessibleName('5222 مصروف 22');
  });

  it('shows the empty text with no match', async () => {
    server.use(...accountsEndpoint());
    renderUi(<Field createAction={{ label: 'حساب جديد', to: '/accounts/new?returnTo=/journal-entries/new' }} />);

    fireEvent.change(box(), { target: { value: '9999' } });
    expect(await screen.findByText('لا نتيجة لـ «9999»')).toBeInTheDocument();
    expect(screen.queryAllByRole('option', { name: /^\d{4} / })).toHaveLength(0);
    // The screen's create action stays reachable from the keyboard.
    expect(screen.getByRole('option', { name: 'حساب جديد' })).toBeInTheDocument();
  });

  it('a chosen Latin name reads left to right, so a narrow box cuts its end and not its start', async () => {
    const names: Account[] = [
      { id: 1, code: 'C-1', name_ar: 'Al-Quds Trading Ltd.' },
      { id: 2, code: 'C-2', name_ar: 'شركة Alpha' },
    ];
    server.use(http.get('*/api/v1/accounts/:id', ({ params }) => HttpResponse.json({ data: names.find((n) => String(n.id) === params.id) })));
    const { unmount } = renderUi(<Field initial={1} />);
    await waitFor(() => expect(box()).toHaveValue('Al-Quds Trading Ltd.'));
    expect(box()).toHaveAttribute('dir', 'ltr');
    unmount();
    renderUi(<Field initial={2} />);
    await waitFor(() => expect(box()).toHaveValue('شركة Alpha'));
    expect(box()).not.toHaveAttribute('dir');
  });

  it('runs a create action given as a function, with the list closed', async () => {
    server.use(...accountsEndpoint());
    const create = vi.fn();
    renderUi(<Field createAction={{ label: 'حساب جديد', to: create }} />);
    fireEvent.click(box());
    fireEvent.click(await screen.findByRole('option', { name: 'حساب جديد' }));
    expect(create).toHaveBeenCalledTimes(1);
    expect(box()).toHaveAttribute('aria-expanded', 'false');
  });

  it('shows a failed search with a retry that works from the keyboard', async () => {
    let fail = true;
    server.use(
      http.get('*/api/v1/accounts', () =>
        fail ? HttpResponse.json({ message: '' }, { status: 404 }) : HttpResponse.json({ data: accounts.slice(0, 1), meta: { page: 1, per_page: 25, total: 1 } }),
      ),
    );
    renderUi(<Field />);
    fireEvent.change(box(), { target: { value: '1101' } });
    expect(await screen.findByRole('alert')).toHaveTextContent('تعذّر البحث');
    fail = false;
    fireEvent.keyDown(box(), { key: 'Enter' });
    expect(await screen.findByRole('option', { name: '1101 الصندوق الرئيسي' })).toBeInTheDocument();
  });

  it('shows a value it was given by id, from the server', async () => {
    server.use(...accountsEndpoint());
    renderUi(<Field initial={1111} />);
    await waitFor(() => expect(box()).toHaveValue('بنك فلسطين - دولار'));
    expect(screen.getByText('1111')).toHaveAttribute('dir', 'ltr');
  });

  it('erasing the text and leaving clears the value', async () => {
    server.use(...accountsEndpoint());
    const onPick = vi.fn();
    renderUi(<Field initial={1101} onPick={onPick} />);
    await waitFor(() => expect(box()).toHaveValue('الصندوق الرئيسي'));
    fireEvent.change(box(), { target: { value: '' } });
    fireEvent.blur(box());
    expect(onPick).toHaveBeenLastCalledWith(null);
    expect(box()).toHaveValue('');
  });

  it('erasing the text and clicking elsewhere clears the value; Escape keeps it', async () => {
    server.use(...accountsEndpoint());
    const onPick = vi.fn();
    renderUi(
      <>
        <Field initial={1101} onPick={onPick} />
        <button type='button'>غيره</button>
      </>,
    );
    await waitFor(() => expect(box()).toHaveValue('الصندوق الرئيسي'));

    // Escape after erasing is a cancel: the account stays.
    fireEvent.change(box(), { target: { value: '' } });
    fireEvent.keyDown(box(), { key: 'Escape' });
    expect(box()).toHaveValue('الصندوق الرئيسي');
    expect(onPick).not.toHaveBeenCalled();

    // A click outside the open list after erasing clears it, as leaving by Tab does.
    fireEvent.change(box(), { target: { value: '' } });
    await screen.findByRole('listbox');
    await new Promise((resolve) => setTimeout(resolve, 20)); // Radix listens for outside clicks a tick after opening.
    // The list may close before the box loses focus: the clearing holds in either order.
    fireEvent.pointerDown(screen.getByRole('button', { name: 'غيره' }));
    fireEvent.click(screen.getByRole('button', { name: 'غيره' }));
    expect(box()).toHaveAttribute('aria-expanded', 'false');
    fireEvent.blur(box());
    expect(onPick).toHaveBeenLastCalledWith(null);
    expect(box()).toHaveValue('');
  });

  it('reads a given id as one path segment and says when it is not found', async () => {
    const asked: string[] = [];
    server.use(
      http.get('*/api/v1/accounts/*', ({ request }) => {
        asked.push(new URL(request.url).pathname);
        return HttpResponse.json({ message: '' }, { status: 404 });
      }),
    );
    renderUi(
      <EntityPicker<Account> aria-label='الحساب' endpoint='/api/v1/accounts' display={{ code: 'code', name: 'name_ar' }} value='../users/5' onChange={() => {}} />,
    );
    await waitFor(() => expect(asked).toEqual(['/api/v1/accounts/..%2Fusers%2F5']));
    expect(await screen.findByPlaceholderText('السجل غير موجود، اختر غيره')).toHaveAttribute('aria-invalid', 'true');
  });

  it('an empty id is no value', async () => {
    const asked = vi.fn();
    server.use(http.get('*/api/v1/accounts/*', () => void asked()), http.get('*/api/v1/accounts', () => void asked()));
    renderUi(<EntityPicker<Account> aria-label='الحساب' endpoint='/api/v1/accounts' display={{ code: 'code', name: 'name_ar' }} value='' onChange={() => {}} />);
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(asked).not.toHaveBeenCalled();
    expect(box()).toHaveValue('');
    expect(box()).toHaveAttribute('placeholder', 'ابحث بالرمز أو الاسم');
  });

  it('shows a record the screen already holds without asking the server', async () => {
    const asked = vi.fn();
    server.use(http.get('*/api/v1/accounts/*', () => void asked()));
    renderUi(
      <EntityPicker<Account> aria-label='الحساب' endpoint='/api/v1/accounts' display={{ code: 'code', name: 'name_ar' }} value={1101} selected={accounts[0]} onChange={() => {}} />,
    );
    expect(box()).toHaveValue('الصندوق الرئيسي');
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(asked).not.toHaveBeenCalled();
  });
});

