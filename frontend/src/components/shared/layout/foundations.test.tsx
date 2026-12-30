import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { useState, type ReactNode } from 'react';
import { createMemoryRouter, Link, MemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { Providers } from '@/app/providers';
import { AuthFoundation } from '@/app/dev/foundations/Auth';
import { DocumentFormFoundation } from '@/app/dev/foundations/DocumentForm';
import { DocumentViewFoundation } from '@/app/dev/foundations/DocumentView';
import { FormFoundation } from '@/app/dev/foundations/Form';
import { ReportFoundation } from '@/app/dev/foundations/Report';
import { SettingsFoundation } from '@/app/dev/foundations/Settings';
import { TreeFoundation } from '@/app/dev/foundations/Tree';
import { AuthPage, AuthPageAction } from './auth-page';
import { DashboardPage } from './dashboard-page';
import { DocumentFormPage } from './document-form-page';
import { DocumentViewPage, InfoGrid } from './document-view-page';
import { FormPage, FormSection } from './form-page';
import { ListPage, PaneHeader } from './list-page';
import { SettingsPage } from './settings-page';
import { TreePage } from './tree-page';
import { ReportPage } from './report-page';
import { StatsStrip, StatsStripSkeleton, type StatFigure } from './stats-strip';

// jsdom has no pointer capture and no scrolling into view; Radix Select calls both.
beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

function renderAt(ui: ReactNode) {
  const router = createMemoryRouter([{ path: '*', element: ui }]);
  return render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
}

const withProviders = (ui: ReactNode) => <Providers>{ui}</Providers>;

const regions = (root: HTMLElement) => [...root.querySelectorAll<HTMLElement>('[data-region]')].map((el) => el.dataset.region);

// As the API gives them (screens S3, 1.1): already formatted strings, a comparison or a note.
const figures: StatFigure[] = [
  { key: 'count', label: 'عدد الفواتير', value: '128', comparison: { change: '+12.5%', tone: 'good' } },
  { key: 'invoiced', label: 'إجمالي المفوتر', value: '184,250.00', unit: 'شيكل', comparison: { change: '-3.1%', tone: 'bad' } },
  { key: 'collected', label: 'المحصَّل', value: '0.00', unit: 'شيكل', comparison: { change: null, tone: 'neutral' } },
  { key: 'overdue', label: 'المتأخر', value: '-1,030.25', unit: 'شيكل', note: 'حتى اليوم' },
];

describe('the page foundations', () => {
  it('the list page shows its regions in order', () => {
    const { container, rerender } = render(
      withProviders(
      <ListPage
        header={<h1>فواتير المبيعات</h1>}
        toolbar={<button type='button'>تصفية</button>}
        strip={<p>الإحصاءات</p>}
        table={<table aria-label='الفواتير' />}
        bulk={<p>محددة</p>}
        pager={<p>الصفحات</p>}
      />),
    );
    expect(regions(container)).toEqual(['header', 'toolbar', 'strip', 'table', 'bulk', 'pager']);
    // The page heading leads, and the table stays inside its own region.
    expect(within(container.querySelector<HTMLElement>('[data-region="table"]')!).getByRole('table')).toBeInTheDocument();

    // "عرض الإحصاءات" off and nothing ticked: the strip and the bulk bar leave no empty region behind.
    rerender(withProviders(<ListPage header={<h1>فواتير المبيعات</h1>} toolbar={<span />} table={<table />} pager={<p>الصفحات</p>} />));
    expect(regions(container)).toEqual(['header', 'toolbar', 'table', 'pager']);
  });

  it('a two-pane list puts the end pane beside the table, and a phone shows the pane its route names', () => {
    const { container, rerender } = render(
      withProviders(<ListPage header={<h1>العملات وأسعار الصرف</h1>} table={<table aria-label='العملات' />} side={<section aria-label='أسعار الصرف' />} />),
    );
    expect(regions(container)).toEqual(['header', 'panes', 'table', 'side']);
    const pane = (name: string) => container.querySelector<HTMLElement>(`[data-region="${name}"]`)!;
    // The phone opens on the table; the side is a page of its own.
    expect(pane('side')).toHaveClass('max-md:hidden');
    expect(pane('table')).not.toHaveClass('max-md:hidden');
    rerender(withProviders(<ListPage header={<h1>العملات وأسعار الصرف</h1>} table={<table />} side={<section />} phonePane='side' />));
    expect(pane('table')).toHaveClass('max-md:hidden');
    expect(pane('header')).toHaveClass('max-md:hidden');
    expect(pane('side')).not.toHaveClass('max-md:hidden');
  });

  it('a pane header names its pane, with a back link on a phone and its action', () => {
    render(
      withProviders(
        <MemoryRouter>
          <section aria-labelledby='rates'>
            <PaneHeader id='rates' title='أسعار دولار أمريكي' back={{ to: '/currencies', label: 'العودة إلى العملات' }} action={<button type='button'>سعر جديد</button>} />
          </section>
        </MemoryRouter>,
      ),
    );
    expect(screen.getByRole('region', { name: 'أسعار دولار أمريكي' })).toBeInTheDocument();
    expect(screen.getByRole('heading', { level: 2, name: 'أسعار دولار أمريكي' })).toBeInTheDocument();
    const back = screen.getByRole('link', { name: 'العودة إلى العملات' });
    expect(back).toHaveAttribute('href', '/currencies');
    expect(back).toHaveClass('md:hidden');
    expect(screen.getByRole('button', { name: 'سعر جديد' })).toBeInTheDocument();
  });

  it('the report page has no checkbox column and has a totals row', () => {
    // The foundation has no bulk bar to give: a report takes no selection.
    const { container } = render(
      withProviders(<ReportPage header={<h1>دفتر الأستاذ</h1>} filters={<span />} onApply={() => {}} strip={<p />} table={<table />} pager={<p />} />),
    );
    expect(regions(container)).toEqual(['header', 'filters', 'strip', 'table', 'pager']);
    expect(container.querySelector('[data-region="bulk"]')).toBeNull();

    // The report page every report copies, with its placeholder ledger.
    const { container: page } = renderAt(<ReportFoundation />);
    const table = screen.getByRole('table', { name: 'دفتر الأستاذ' });
    expect(within(table).queryByRole('checkbox')).toBeNull();
    // The API's totals row, in the table's footer, under the ledger's double rule.
    const totals = within(table).getAllByRole('rowgroup').at(-1)!;
    expect(totals.tagName).toBe('TFOOT');
    expect(within(totals).getByRole('row')).toHaveTextContent('المجموع');
    expect(page.querySelector('[data-region="bulk"]')).toBeNull();
  });

  it('the report bar applies only on "عرض", in the bar and in the phone sheet', async () => {
    const onApply = vi.fn();
    render(withProviders(<ReportPage header={<h1>دفتر الأستاذ</h1>} filters={<input aria-label='الحساب' />} onApply={onApply} table={<table />} />));
    // One copy of the fields at a time.
    fireEvent.change(screen.getByLabelText('الحساب'), { target: { value: '1101' } });
    expect(onApply).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'عرض' }));
    expect(onApply).toHaveBeenCalledTimes(1);

    // The phone's "تصفية" opens the same fields as a sheet; "عرض" at its bottom applies and closes it.
    fireEvent.click(screen.getByRole('button', { name: 'تصفية' }));
    const sheet = await screen.findByRole('dialog', { name: 'تصفية' });
    expect(screen.getAllByLabelText('الحساب')).toHaveLength(1);
    fireEvent.click(within(sheet).getByRole('button', { name: 'عرض' }));
    expect(onApply).toHaveBeenCalledTimes(2);
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  });

  it('the statistics strip shows four figures as given', () => {
    render(
      <Providers>
        <StatsStrip label='إحصاءات فواتير المبيعات' figures={figures} />
      </Providers>,
    );
    const strip = screen.getByRole('group', { name: 'إحصاءات فواتير المبيعات' });
    const terms = within(strip).getAllByRole('term');
    expect(terms.map((term) => term.textContent)).toEqual(['عدد الفواتير', 'إجمالي المفوتر', 'المحصَّل', 'المتأخر']);
    // Each figure exactly as given, left to right inside the Arabic text: a negative and a zero too.
    for (const value of ['128', '184,250.00', '0.00', '-1,030.25']) {
      const figure = within(strip).getByText(value);
      expect(figure).toHaveAttribute('dir', 'ltr');
    }
    // The comparison names its period and isolates the signed change.
    const change = within(strip).getByText('+12.5%');
    expect(change.tagName).toBe('BDI');
    expect(change).toHaveAttribute('dir', 'ltr');
    expect(within(strip).getAllByText('عن الفترة السابقة')).toHaveLength(3);
    // A change with no previous figure is a dash; a figure "as of today" has its note instead.
    expect(within(strip).getByText('—')).toBeInTheDocument();
    expect(within(strip).getByText('حتى اليوم')).toBeInTheDocument();
    expect(within(strip).getAllByText('شيكل')).toHaveLength(3);
  });

  it('the statistics strip refuses a fifth figure and has its skeleton', () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    const fifth = { key: 'fifth', label: 'خامس', value: '1' };
    expect(() => render(withProviders(<StatsStrip label='إحصاءات' figures={[...figures, fifth]} />))).toThrow(/at most four/);
    vi.restoreAllMocks();

    render(
      <Providers>
        <StatsStripSkeleton count={4} />
      </Providers>,
    );
    expect(screen.getByTestId('stats-strip-skeleton')).toHaveAttribute('aria-busy', 'true');
  });

  it('the dashboard page lays its widgets in a grid, in the order given', () => {
    const { container } = render(
      withProviders(<DashboardPage
        header={<h1>لوحة التحكم</h1>}
        filters={<span />}
        strip={<p />}
        widgets={[
          { key: 'revenue', title: 'الإيرادات والمصروفات', children: <p>أعمدة</p> },
          { key: 'cash', title: 'رصيد النقد والبنوك', children: <p>خط</p> },
        ]}
      />),
    );
    expect(regions(container)).toEqual(['header', 'filters', 'strip', 'widgets']);
    const widgets = within(container.querySelector<HTMLElement>('[data-region="widgets"]')!).getAllByRole('region');
    expect(widgets).toHaveLength(2);
    expect(within(widgets[0]!).getByRole('heading', { name: 'الإيرادات والمصروفات' })).toBeInTheDocument();
    expect(within(widgets[1]!).getByRole('heading', { name: 'رصيد النقد والبنوك' })).toBeInTheDocument();
  });

  it('the form page asks before any move away while it has unsaved changes, and on closing the tab (decision 93)', async () => {
    function Guarded() {
      const [changed, setChanged] = useState(false);
      return (
        <FormPage header={<h1>مستخدم جديد</h1>} leaveGuard={changed} onSubmit={() => {}}>
          <input aria-label='الاسم' onChange={() => setChanged(true)} />
          <Link to='/users'>المستخدمون</Link>
        </FormPage>
      );
    }
    const router = createMemoryRouter(
      [
        { path: '/users', element: <h1>القائمة</h1> },
        { path: '/users/new', element: <Guarded /> },
      ],
      { initialEntries: ['/users', '/users/new'], initialIndex: 1 },
    );
    render(
      <Providers>
        <RouterProvider router={router} />
      </Providers>,
    );
    const unload = () => {
      const event = new Event('beforeunload', { cancelable: true });
      window.dispatchEvent(event);
      return event.defaultPrevented;
    };

    // Unchanged: a link leaves at once, and the tab closes without a question.
    expect(unload()).toBe(false);
    fireEvent.click(screen.getByRole('link', { name: 'المستخدمون' }));
    await waitFor(() => expect(router.state.location.pathname).toBe('/users'));
    expect(screen.queryByRole('alertdialog')).toBeNull();

    // Changed: a link asks; "إلغاء" stays on the form with what was typed.
    await act(() => router.navigate('/users/new'));
    fireEvent.change(screen.getByLabelText('الاسم'), { target: { value: 'سلمى' } });
    fireEvent.click(screen.getByRole('link', { name: 'المستخدمون' }));
    let dialog = await screen.findByRole('alertdialog');
    expect(within(dialog).getByText('ترك التغييرات؟')).toBeInTheDocument();
    expect(within(dialog).getByText('لم تُحفظ التغييرات التي أدخلتها في هذا النموذج، وستضيع إن خرجت')).toBeInTheDocument();
    fireEvent.click(within(dialog).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
    expect(router.state.location.pathname).toBe('/users/new');
    expect(screen.getByLabelText('الاسم')).toHaveValue('سلمى');

    // Closing or reloading the tab asks with the browser's own question.
    expect(unload()).toBe(true);

    // The browser's back button asks too; "ترك التغييرات" leaves.
    await act(() => router.navigate(-1));
    dialog = await screen.findByRole('alertdialog');
    expect(router.state.location.pathname).toBe('/users/new');
    fireEvent.click(within(dialog).getByRole('button', { name: 'ترك التغييرات' }));
    await waitFor(() => expect(router.state.location.pathname).toBe('/users'));
    // The router's state moves at once, but React draws the new page later (a transition); the listener goes
    // in LeaveGuard's effect cleanup, which can run just after that: wait for the list page, then for the cleanup.
    await screen.findByRole('heading', { name: 'القائمة' });
    await waitFor(() => expect(unload()).toBe(false));
  });

  it('the guard asks again after a move it let through that kept the form on screen (a new address of the same page)', async () => {
    function Guarded() {
      const [changed, setChanged] = useState(false);
      return (
        <FormPage header={<h1>الإعدادات</h1>} leaveGuard={changed} onSubmit={() => {}}>
          <input aria-label='الاسم' onChange={() => setChanged(true)} />
          <Link to='/settings?tab=numbering'>الترقيم</Link>
          <Link to='/users'>المستخدمون</Link>
        </FormPage>
      );
    }
    const router = createMemoryRouter([
      { path: '/settings', element: <Guarded /> },
      { path: '/users', element: <h1>القائمة</h1> },
    ], { initialEntries: ['/settings'] });
    render(
      <Providers>
        <RouterProvider router={router} />
      </Providers>,
    );
    fireEvent.change(screen.getByLabelText('الاسم'), { target: { value: 'سلمى' } });
    fireEvent.click(screen.getByRole('link', { name: 'الترقيم' }));
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'ترك التغييرات' }));
    await waitFor(() => expect(router.state.location.search).toBe('?tab=numbering'));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());

    // Still changed, still on screen: the next move asks, and "إلغاء" closes the question.
    fireEvent.click(screen.getByRole('link', { name: 'المستخدمون' }));
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
    expect(router.state.location.pathname).toBe('/settings');
  });

  it('the form page has one main action', () => {
    const onSubmit = vi.fn((event: { preventDefault: () => void }) => event.preventDefault());
    const { container } = render(
      withProviders(
        <FormPage
          header={<h1>مستخدم جديد</h1>}
          main={<button type='submit'>حفظ</button>}
          actions={<button type='button'>إلغاء</button>}
          message={<p role='alert'>تعذّر الحفظ</p>}
          onSubmit={onSubmit}
        >
          <FormSection title='البيانات'>
            <input aria-label='الاسم' />
          </FormSection>
          <FormSection title='الصلاحيات'>
            <input aria-label='الدور' />
          </FormSection>
        </FormPage>,
      ),
    );
    expect(regions(container)).toEqual(['header', 'actions', 'message', 'sections']);
    // One slot for the main action, holding the one button given, after the other actions.
    const mains = container.querySelectorAll('[data-main-action]');
    expect(mains).toHaveLength(1);
    expect(mains[0]).toHaveTextContent('حفظ');
    const actions = container.querySelector<HTMLElement>('[data-region="actions"]')!;
    expect(within(actions).getAllByRole('button').map((button) => button.textContent)).toEqual(['إلغاء', 'حفظ']);
    // The sections are named groups in one column; the main action submits the form.
    expect(screen.getByRole('group', { name: 'البيانات' })).toBeInTheDocument();
    expect(screen.getByRole('group', { name: 'الصلاحيات' })).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'حفظ' }));
    expect(onSubmit).toHaveBeenCalledTimes(1);

    // Read-only: the screen gives no main action, and no empty slot is left behind.
    const { container: readOnly } = render(withProviders(<FormPage header={<h1>المستخدم</h1>} onSubmit={() => {}}>{null}</FormPage>));
    expect(readOnly.querySelector('[data-main-action]')).toBeNull();
    expect(readOnly.querySelector('[data-region="actions"]')).toBeNull();
  });

  describe('on a phone', () => {
    // jsdom has no media queries: answer the foundations' phone query (below md, 768 px) as a phone does.
    const asPhone = (phone: boolean) => {
      window.matchMedia = ((query: string) => ({
        matches: phone && query.includes('max-width'),
        media: query,
        onchange: null,
        addEventListener: () => {},
        removeEventListener: () => {},
        addListener: () => {},
        removeListener: () => {},
        dispatchEvent: () => false,
      })) as typeof window.matchMedia;
    };
    afterEach(() => {
      // @ts-expect-error jsdom has none; the foundations treat a missing matchMedia as a wide screen.
      delete window.matchMedia;
    });

    const documentForm = () => (
      <DocumentFormPage
        header={<h1>قيد يومية جديد</h1>}
        unsaved
        main={<button type='button'>ترحيل</button>}
        actions={<button type='button'>حفظ كمسودة</button>}
        fields={<input aria-label='التاريخ' />}
        lines={<table aria-label='الأسطر' />}
        totals={<p>الفرق 0.00</p>}
        onSubmit={() => {}}
      />
    );

    it('the document form moves its actions to a bottom bar on a phone', () => {
      asPhone(false);
      const { container, unmount } = render(withProviders(documentForm()));
      expect(regions(container)).toEqual(['header', 'actions', 'fields', 'lines', 'totals']);
      expect(screen.getByText('تغييرات غير محفوظة')).toBeInTheDocument();
      expect(container.querySelector('[data-region="bottom-bar"]')).toBeNull();
      unmount();

      asPhone(true);
      const { container: phone } = render(withProviders(documentForm()));
      // The header keeps its title; the actions leave it for the bar at the bottom, the totals fixed above it.
      expect(phone.querySelector('[data-region="header"] [data-region="actions"]')).toBeNull();
      const bar = phone.querySelector<HTMLElement>('[data-region="bottom-bar"]')!;
      expect(within(bar).getAllByRole('button').map((button) => button.textContent)).toEqual(['ترحيل', 'حفظ كمسودة']);
      const dock = bar.parentElement!;
      expect([...dock.children].map((child) => (child as HTMLElement).dataset.region)).toEqual(['totals', 'bottom-bar']);
      // Each region shows once: the buttons and the totals are not drawn twice.
      expect(screen.getAllByRole('button', { name: 'ترحيل' })).toHaveLength(1);
      expect(screen.getAllByText('الفرق 0.00')).toHaveLength(1);
    });

    it('the simple form moves its main action to the bottom bar on a phone', () => {
      asPhone(true);
      const { container } = render(withProviders(<FormPage header={<h1>مستخدم جديد</h1>} main={<button type='submit'>حفظ</button>} onSubmit={() => {}}>{null}</FormPage>));
      const bar = container.querySelector<HTMLElement>('[data-region="bottom-bar"]')!;
      expect(within(bar).getByRole('button', { name: 'حفظ' })).toBeInTheDocument();
      expect(container.querySelector('[data-region="header"] [data-region="actions"]')).toBeNull();
    });
  });

  it('the document form saves on Ctrl+S and posts on Ctrl+Enter', () => {
    const save = vi.fn();
    const post = vi.fn();
    render(
      withProviders(
        <DocumentFormPage header={<h1>قيد</h1>} fields={<input aria-label='المرجع' />} lines={<table />} onSubmit={() => {}} shortcuts={{ save, post }} />,
      ),
    );
    const field = screen.getByLabelText('المرجع');
    fireEvent.keyDown(field, { key: 's', ctrlKey: true });
    expect(save).toHaveBeenCalledTimes(1);
    fireEvent.keyDown(field, { key: 'Enter', ctrlKey: true });
    expect(post).toHaveBeenCalledTimes(1);
    fireEvent.keyDown(field, { key: 's' });
    expect(save).toHaveBeenCalledTimes(1);
    // A held key runs it once; the browser's own Ctrl+S is never left to run.
    fireEvent.keyDown(field, { key: 's', ctrlKey: true, repeat: true });
    expect(save).toHaveBeenCalledTimes(1);
    expect(fireEvent.keyDown(field, { key: 's', ctrlKey: true, repeat: true })).toBe(false);
  });

  it('the document form gives the focus back after sending: to the first refused field, else to where it was', () => {
    const page = (busy: boolean, refused: boolean) =>
      withProviders(
        <DocumentFormPage
          header={<h1>فاتورة</h1>}
          busy={busy}
          fields={
            <fieldset disabled={busy}>
              <input aria-label='التاريخ' aria-invalid={refused || undefined} />
              <input aria-label='المرجع' />
            </fieldset>
          }
          lines={<table />}
          notes={<p>ملاحظات</p>}
          onSubmit={() => {}}
        />,
      );
    const { container, rerender } = render(page(false, false));
    expect(regions(container)).toEqual(['header', 'fields', 'lines', 'notes']);
    const send = (refused: boolean) => {
      screen.getByLabelText('المرجع').focus();
      rerender(page(true, false));
      (document.activeElement as HTMLElement).blur();
      rerender(page(false, refused));
    };
    send(false);
    expect(screen.getByLabelText('المرجع')).toHaveFocus();
    send(true);
    expect(screen.getByLabelText('التاريخ')).toHaveFocus();
  });

  it('the settings page switches tabs with Left and Right mirrored', async () => {
    const tabs = [
      { key: 'company', label: 'بيانات الشركة' },
      { key: 'numbering', label: 'الترقيم' },
      { key: 'defaults', label: 'الإعدادات الافتراضية' },
    ];
    function Settings() {
      // Each tab is its own route: the screen holds the current one and the foundation only reports a choice.
      const [tab, setTab] = useState('company');
      return (
        <SettingsPage header={<h1>إعدادات الشركة</h1>} label='أقسام الإعدادات' tabs={tabs} tab={tab} onTabChange={setTab}>
          <p>محتوى {tab}</p>
        </SettingsPage>
      );
    }
    const { container } = render(withProviders(<Settings />));
    expect(regions(container)).toEqual(['header', 'tabs', 'tab']);
    const list = screen.getByRole('tablist', { name: 'أقسام الإعدادات' });
    const first = within(list).getByRole('tab', { name: 'بيانات الشركة' });
    expect(first).toHaveAttribute('aria-selected', 'true');
    expect(screen.getByRole('tabpanel')).toHaveTextContent('محتوى company');

    // Right to left: the next tab sits to the left, so Left moves forward and Right moves back.
    first.focus();
    fireEvent.keyDown(first, { key: 'ArrowLeft' });
    const second = within(list).getByRole('tab', { name: 'الترقيم' });
    await waitFor(() => expect(second).toHaveAttribute('aria-selected', 'true'));
    expect(screen.getByRole('tabpanel')).toHaveTextContent('محتوى numbering');
    fireEvent.keyDown(second, { key: 'ArrowRight' });
    await waitFor(() => expect(first).toHaveAttribute('aria-selected', 'true'));
  });

  it('the document view has its state, print and the history link, and the public page one card', () => {
    const onPrint = vi.fn();
    const { container } = render(
      withProviders(
        <DocumentViewPage
          header={<h1>JV-2026-00042</h1>}
          actions={<button type='button'>عكس القيد</button>}
          onPrint={onPrint}
          history={<a href='/audit-log'>السجل</a>}
          banners={<p>هذا القيد معكوس</p>}
          info={<InfoGrid items={[{ key: 'date', label: 'التاريخ', value: '01/03/2026' }, { key: 'description', label: 'البيان', value: 'إيجار', wide: true }]} />}
          lines={<table />}
          totals={<p />}
        />,
      ),
    );
    expect(regions(container)).toEqual(['header', 'actions', 'banners', 'info', 'lines', 'totals']);
    fireEvent.click(screen.getByRole('button', { name: 'طباعة' }));
    expect(onPrint).toHaveBeenCalledTimes(1);
    expect(screen.getByRole('link', { name: 'السجل' })).toBeInTheDocument();
    // Nothing that acts is printed.
    expect(container.querySelector('[data-region="actions"]')).toHaveClass('print:hidden');
    expect(within(container.querySelector<HTMLElement>('[data-region="info"]')!).getAllByRole('term').map((term) => term.textContent)).toEqual(['التاريخ', 'البيان']);

    render(
      withProviders(
        <AuthPage title='تسجيل الدخول' footer={<a href='/forgot-password'>نسيت كلمة المرور؟</a>}>
          <input aria-label='البريد الإلكتروني' />
        </AuthPage>,
      ),
    );
    const main = screen.getByRole('main');
    expect(within(main).getByText('المحاسب')).toBeInTheDocument();
    expect(within(main).getByRole('heading', { level: 1, name: 'تسجيل الدخول' })).toBeInTheDocument();
    expect(within(main).getByRole('link', { name: 'نسيت كلمة المرور؟' })).toBeInTheDocument();
  });

  it('the wide public card is wider than the sign-in card, and its main action stays in sight at the bottom on a phone (S1-02 part 1)', () => {
    const { container } = render(
      withProviders(
        <AuthPage title='تسجيل شركة جديدة' wide>
          <form>
            <AuthPageAction>
              <button type='submit'>إنشاء الشركة</button>
            </AuthPageAction>
          </form>
        </AuthPage>,
      ),
    );
    expect(container.querySelector('main > div')).toHaveClass('max-w-2xl');
    const action = container.querySelector('[data-main-action]');
    expect(action).toContainElement(screen.getByRole('button', { name: 'إنشاء الشركة' }));
    // It runs out over the card's padding at the card's foot, so it is the last thing in the card.
    expect(container.querySelector('main > div > div')?.lastElementChild?.lastElementChild).toBe(action);
    // Fixed to the bottom of the screen below md, in its place in the card from md up.
    expect(action).toHaveClass('sticky', 'bottom-0', 'md:static');
    // A field that takes focus scrolls clear of the bar, never under it (WCAG 2.4.11).
    expect(container.querySelector('main > div > div')).toHaveClass('max-md:**:scroll-mb-20');
  });

  it('the tree page shows its count line under the tree', () => {
    const { container } = render(
      withProviders(<TreePage header={<h1>شجرة الحسابات</h1>} toolbar={<input aria-label='بحث' />} tree={<table />} count='5 حسابات رئيسية' footer={<a href='/'>التالي</a>} />),
    );
    expect(regions(container)).toEqual(['header', 'toolbar', 'tree', 'count', 'footer']);
  });

  it.each([
    ['form', <FormFoundation />, 'سلمى الخطيب'],
    ['document form', <DocumentFormFoundation />, 'قيد يومية'],
    ['document view', <DocumentViewFoundation />, 'قيد يومية JV-2026-00042'],
    ['tree', <TreeFoundation />, 'شجرة الحسابات'],
    ['settings', <SettingsFoundation />, 'إعدادات الشركة'],
    ['public card', <AuthFoundation />, 'تسجيل الدخول'],
  ])('the %s dev page renders its placeholder with one main action at most', (_, page, title) => {
    const { container } = renderAt(page);
    expect(screen.getByRole('heading', { level: 1, name: title })).toBeInTheDocument();
    expect(container.querySelectorAll('[data-main-action]').length).toBeLessThanOrEqual(1);
  });
});
