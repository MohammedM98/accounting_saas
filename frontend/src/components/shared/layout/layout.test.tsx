import { RiDashboardLine, RiFileList3Line, RiReceiptLine, RiShoppingBag3Line } from '@remixicon/react';
import { fireEvent, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { Providers } from '@/app/providers';
import { BranchYearSwitch, BranchYearSwitchSkeleton } from './branch-year-switch';
import { Sidebar, SidebarSkeleton, type SidebarSection } from './sidebar';
import { TopBar, TopBarSkeleton } from './top-bar';
import { UserMenu, UserMenuSkeleton } from './user-menu';

// jsdom has no pointer capture and no scrolling into view; Radix Select and Dropdown call both.
beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});
afterEach(() => {
  localStorage.clear();
  vi.restoreAllMocks();
});

function renderAt(path: string, ui: ReactNode) {
  const router = createMemoryRouter([{ path: '*', element: ui }], { initialEntries: [path] });
  return render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
}

const sections: SidebarSection[] = [
  { key: 'home', items: [{ key: 'dashboard', label: 'لوحة التحكم', to: '/dashboard', icon: RiDashboardLine }] },
  {
    key: 'sales',
    label: 'المبيعات',
    items: [
      {
        key: 'sales-invoices',
        label: 'فواتير المبيعات',
        to: '/sales-invoices',
        icon: RiReceiptLine,
        count: { value: 3, label: 'مسودات' },
      },
      { key: 'sales-returns', label: 'مرتجعات المبيعات', to: '/returns?type=sales_return', icon: RiFileList3Line },
    ],
  },
  {
    key: 'purchases',
    label: 'المشتريات',
    items: [
      { key: 'purchase-returns', label: 'مرتجعات المشتريات', to: '/returns?type=purchase_return', icon: RiShoppingBag3Line },
    ],
  },
  { key: 'settings', label: 'الإعدادات', items: [] },
];

const branches = [
  { id: 1, name: 'الفرع الرئيسي' },
  { id: 2, name: 'رام الله' },
];
const years = [
  { id: 10, name: '2026' },
  { id: 11, name: '2027' },
];

function choose(trigger: HTMLElement, option: string) {
  fireEvent.keyDown(trigger, { key: 'Enter' });
  fireEvent.click(screen.getByRole('option', { name: option }));
}

describe('the shell pieces', () => {
  it('the sidebar marks the current item and hides an empty section', () => {
    renderAt('/returns?type=sales_return', <Sidebar sections={sections} />);

    const nav = screen.getByRole('navigation');
    const current = within(nav).getByRole('link', { name: 'مرتجعات المبيعات' });
    expect(current).toHaveAttribute('aria-current', 'page');
    // The same path with another query is another item.
    expect(within(nav).getByRole('link', { name: 'مرتجعات المشتريات' })).not.toHaveAttribute('aria-current');
    expect(within(nav).getByRole('link', { name: /فواتير المبيعات/ })).not.toHaveAttribute('aria-current');

    // A count is drawn with its meaning for screen readers; an item without one has none.
    expect(within(nav).getByRole('link', { name: /فواتير المبيعات/ })).toHaveTextContent('3 مسودات');

    // Sections with items are labelled; the empty one is not drawn at all.
    expect(within(nav).getByText('المبيعات')).toBeInTheDocument();
    expect(within(nav).queryByText('الإعدادات')).not.toBeInTheDocument();
    expect(within(nav).getAllByRole('list')).toHaveLength(3);

    // A deeper page of an item keeps the item current.
    renderAt('/sales-invoices/12', <Sidebar sections={sections} />);
    expect(screen.getAllByRole('link', { name: /فواتير المبيعات/ })[1]).toHaveAttribute('aria-current', 'page');
  });

  it('the switch keeps the branch per user in the browser', () => {
    const fetchSpy = vi.spyOn(globalThis, 'fetch');
    const onChange = vi.fn();

    const first = renderAt(
      '/',
      <BranchYearSwitch userId={7} branches={branches} years={years} defaultBranchId={null} defaultYearId={11} onChange={onChange} />,
    );
    const branch = screen.getByRole('combobox', { name: 'الفرع' });
    expect(branch).toHaveTextContent('كل الفروع');
    expect(screen.getByRole('combobox', { name: 'السنة المالية' })).toHaveTextContent('2027');

    choose(branch, 'رام الله');
    expect(branch).toHaveTextContent('رام الله');
    expect(onChange).toHaveBeenLastCalledWith({ branchId: 2, yearId: 11 });
    // Only the branch is stored: the year stays on its default until the user picks one.
    expect(localStorage.getItem('shell.branch.7')).toBe('2');
    expect(localStorage.getItem('shell.year.7')).toBeNull();
    first.unmount();

    // The same user finds the choice again; another user starts from their own default.
    const again = renderAt(
      '/',
      <BranchYearSwitch userId={7} branches={branches} years={years} defaultBranchId={null} defaultYearId={11} />,
    );
    expect(screen.getByRole('combobox', { name: 'الفرع' })).toHaveTextContent('رام الله');
    again.unmount();

    const other = renderAt(
      '/',
      <BranchYearSwitch userId={8} branches={branches} years={years} defaultBranchId={1} defaultYearId={11} />,
    );
    expect(screen.getByRole('combobox', { name: 'الفرع' })).toHaveTextContent('الفرع الرئيسي');
    other.unmount();

    // A stored branch that is no longer in the list falls back to the default.
    localStorage.setItem('shell.branch.9', '99');
    renderAt('/', <BranchYearSwitch userId={9} branches={branches} years={years} defaultBranchId={null} defaultYearId={11} />);
    expect(screen.getByRole('combobox', { name: 'الفرع' })).toHaveTextContent('كل الفروع');

    // A list that arrives after the first render still finds the stored choice.
    localStorage.setItem('shell.year.7', '10');
    const late = renderAt('/', <BranchYearSwitch userId={7} branches={branches} defaultBranchId={null} defaultYearId={11} />);
    late.rerender(
      <Providers>
        <RouterProvider
          router={createMemoryRouter([
            {
              path: '*',
              element: (
                <BranchYearSwitch userId={7} branches={branches} years={years} defaultBranchId={null} defaultYearId={11} />
              ),
            },
          ])}
        />
      </Providers>,
    );
    expect(screen.getAllByRole('combobox', { name: 'السنة المالية' }).at(-1)).toHaveTextContent('2026');

    // Nothing is sent to the server.
    expect(fetchSpy).not.toHaveBeenCalled();
  });

  it('the switch is hidden while no list is given', () => {
    const { container } = renderAt('/', <BranchYearSwitch userId={7} defaultBranchId={null} defaultYearId={null} />);
    expect(screen.queryByRole('combobox')).not.toBeInTheDocument();
    expect(container).toBeEmptyDOMElement();

    renderAt('/', <BranchYearSwitch userId={7} years={years} defaultBranchId={null} defaultYearId={10} />);
    expect(screen.queryByRole('combobox', { name: 'الفرع' })).not.toBeInTheDocument();
    expect(screen.getByRole('combobox', { name: 'السنة المالية' })).toHaveTextContent('2026');
  });

  it('the user menu shows the name and role', () => {
    const onSignOut = vi.fn();
    renderAt('/', <UserMenu name='سلمى الخطيب' role='محاسب' onSignOut={onSignOut} />);

    const trigger = screen.getByRole('button', { name: /سلمى الخطيب/ });
    expect(trigger).toHaveTextContent('سلمى الخطيب');
    expect(trigger).toHaveTextContent('محاسب');

    fireEvent.keyDown(trigger, { key: 'Enter' });
    const menu = screen.getByRole('menu');
    expect(within(menu).getByText('سلمى الخطيب')).toBeInTheDocument();
    expect(within(menu).getByText('محاسب')).toBeInTheDocument();
    expect(within(menu).getByRole('menuitem', { name: 'حسابي' })).toHaveAttribute('href', '/account');

    fireEvent.click(within(menu).getByRole('menuitem', { name: 'تسجيل الخروج' }));
    expect(onSignOut).toHaveBeenCalledOnce();
  });

  it('the top bar holds the toggle, the company, the switches and the user menu in order', () => {
    const onMenu = vi.fn();
    renderAt(
      '/',
      <TopBar
        companyName='شركة النور للتجارة'
        onMenu={onMenu}
        menuOpen={false}
        switches={<span>switches</span>}
        userMenu={<span>user</span>}
      />,
    );
    const bar = screen.getByRole('banner');
    expect(bar.textContent).toMatch(/شركة النور للتجارة.*switches.*user/);
    const toggle = within(bar).getByRole('button', { name: 'فتح القائمة' });
    expect(toggle).toHaveAttribute('aria-expanded', 'false');
    fireEvent.click(toggle);
    expect(onMenu).toHaveBeenCalledOnce();
  });

  it('each piece has a skeleton', () => {
    renderAt(
      '/',
      <>
        <SidebarSkeleton />
        <TopBarSkeleton />
        <UserMenuSkeleton />
        <BranchYearSwitchSkeleton />
      </>,
    );
    const skeletons = screen.getAllByTestId(/-skeleton$/);
    expect(skeletons.map((s) => s.dataset.testid)).toEqual([
      'sidebar-skeleton',
      'top-bar-skeleton',
      'user-menu-skeleton',
      'branch-year-switch-skeleton',
    ]);
    for (const s of skeletons) {
      expect(s).toHaveAttribute('aria-busy', 'true');
      // A skeleton has the shape only: no link, button or text of its own.
      expect(within(s).queryByRole('link')).toBeNull();
      expect(within(s).queryByRole('button')).toBeNull();
    }
    expect(screen.getAllByText('جارٍ التحميل')).toHaveLength(4);
  });
});
