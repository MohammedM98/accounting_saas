import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { useState } from 'react';
import { describe, expect, it, vi } from 'vitest';
import { Providers } from '@/app/providers';
import ar from '@/locales/ar.json';
import { ConfirmDialog } from './confirm-dialog';
import { PageHeader } from './page-header';
import { STATUS_STATES, StatusBadge, type StatusKind } from './status-badge';
import { toast } from './toast';

// PK-00-P4-13: PageHeader, StatusBadge, ConfirmDialog, Toast (ui-prompts UI-4).

describe('shared basics', () => {
  it('the header shows one main action', () => {
    const onNew = vi.fn();
    render(
      <Providers>
        <PageHeader
          title='فواتير المبيعات'
          line='المبالغ بالشيكل'
          status={<StatusBadge kind='invoice' state='draft' />}
          unsaved
          mainAction={{ label: 'فاتورة جديدة', onClick: onNew }}
          actions={[{ label: 'تصدير', onClick: () => {} }]}
          menu={[{ label: 'حذف المسودة', onClick: () => {}, tone: 'error' }]}
          autoFocus={false}
        />
      </Providers>,
    );
    // The title is the page's h1, with its line, its state and the unsaved mark beside it.
    expect(screen.getByRole('heading', { level: 1, name: 'فواتير المبيعات' })).toBeInTheDocument();
    expect(screen.getByText('المبالغ بالشيكل')).toBeInTheDocument();
    expect(screen.getByText('مسودة')).toBeInTheDocument();
    expect(screen.getByText('تغييرات غير محفوظة')).toBeInTheDocument();

    // One main action, solid; the others outlined, the menu behind "المزيد".
    const main = document.querySelectorAll('[data-main-action] button, [data-main-action] a');
    expect(main).toHaveLength(1);
    expect(main[0]).toHaveTextContent('فاتورة جديدة');
    fireEvent.click(screen.getByRole('button', { name: 'فاتورة جديدة' }));
    expect(onNew).toHaveBeenCalledTimes(1);
    expect(screen.getByRole('button', { name: 'تصدير' }).closest('[data-main-action]')).toBeNull();
    expect(screen.getByRole('button', { name: 'المزيد' })).toBeInTheDocument();
  });

  it('the header takes focus on its title after navigation', () => {
    render(
      <Providers>
        <PageHeader title='المستخدمون' />
      </Providers>,
    );
    expect(screen.getByRole('heading', { level: 1, name: 'المستخدمون' })).toHaveFocus();
  });

  it('each status has its Arabic word', () => {
    const words = ar.status as unknown as Record<string, Record<string, string>>;
    for (const [kind, states] of Object.entries(STATUS_STATES) as [StatusKind, readonly string[]][]) {
      for (const state of states) {
        const word = words[kind]?.[state];
        expect(word, `${kind}.${state}`).toMatch(/[؀-ۿ]/);
        const { container, unmount } = render(
          <Providers>
            <StatusBadge kind={kind} state={state as never} />
          </Providers>,
        );
        // The word is the badge: its text, never a colour alone.
        expect(container).toHaveTextContent(word!);
        unmount();
      }
    }
    // The glossary's words (conventions C9, screens S3 1.2, S5 1.3) for a few of them.
    expect(words.entry!.posted).toBe('مرحَّل');
    expect(words.invoice!.cancelled).toBe('ملغاة بمرتجع');
    expect(words.cheque_in!.bounced).toBe('مرتجع');
    expect(words.subscription!.suspended).toBe('موقوف لعدم الدفع');
    expect(words.period!.locked).toBe('مقفلة');
    expect(words.user!.inactive).toBe('معطَّل');

    // Overdue is the calculated badge beside an invoice's state.
    render(
      <Providers>
        <StatusBadge kind='invoice' state='approved' overdue />
      </Providers>,
    );
    expect(screen.getByText('معتمدة')).toBeInTheDocument();
    expect(screen.getByText('متأخرة')).toBeInTheDocument();
  });

  it('the dialog focuses the safe button and Escape cancels', async () => {
    const onConfirm = vi.fn(() => Promise.resolve());
    const onOpenChange = vi.fn();
    const { rerender } = render(
      <Providers>
        <ConfirmDialog
          open
          onOpenChange={onOpenChange}
          title='ترحيل القيد'
          body='سيُرحَّل القيد JV-2026-00042 بمبلغ 1,250.00 ولن يمكن تعديله بعد ذلك'
          confirmLabel='ترحيل'
          onConfirm={onConfirm}
        />
      </Providers>,
    );
    const dialog = await screen.findByRole('alertdialog');
    // It says what will happen, and the safe button has the focus.
    expect(within(dialog).getByText(/سيُرحَّل القيد/)).toBeInTheDocument();
    expect(within(dialog).getByRole('button', { name: 'إلغاء' })).toHaveFocus();

    // Escape cancels: nothing is confirmed.
    fireEvent.keyDown(document.activeElement!, { key: 'Escape' });
    expect(onOpenChange).toHaveBeenCalledWith(false);
    expect(onConfirm).not.toHaveBeenCalled();

    // The confirm button confirms, and is busy while it runs.
    let finish: () => void = () => {};
    onConfirm.mockImplementation(() => new Promise<void>((resolve) => (finish = resolve)));
    fireEvent.click(within(dialog).getByRole('button', { name: 'ترحيل' }));
    expect(onConfirm).toHaveBeenCalledTimes(1);
    await waitFor(() => expect(within(dialog).getByRole('button', { name: 'ترحيل' })).toHaveAttribute('aria-busy', 'true'));
    // While it runs, Escape does not close it.
    onOpenChange.mockClear();
    fireEvent.keyDown(document.activeElement!, { key: 'Escape' });
    expect(onOpenChange).not.toHaveBeenCalled();
    await act(async () => finish());
    expect(onOpenChange).toHaveBeenCalledWith(false);

    // Typing the company's name unlocks a block.
    rerender(
      <Providers>
        <ConfirmDialog
          open
          onOpenChange={onOpenChange}
          title='إيقاف الشركة'
          body='لن يستطيع أحد في الشركة الدخول'
          confirmLabel='إيقاف'
          tone='error'
          typeToConfirm='شركة النور'
          onConfirm={onConfirm}
        />
      </Providers>,
    );
    const block = await screen.findByRole('alertdialog');
    const confirm = within(block).getByRole('button', { name: 'إيقاف' });
    expect(confirm).toBeDisabled();
    fireEvent.change(within(block).getByRole('textbox'), { target: { value: 'شركة النور' } });
    expect(confirm).toBeEnabled();

    // Closed by its page and opened again, the name has to be typed again.
    const blockDialog = (open: boolean) => (
      <Providers>
        <ConfirmDialog open={open} onOpenChange={onOpenChange} title='إيقاف الشركة' body='—' confirmLabel='إيقاف' typeToConfirm='شركة النور' onConfirm={onConfirm} />
      </Providers>
    );
    rerender(blockDialog(false));
    rerender(blockDialog(true));
    expect(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'إيقاف' })).toBeDisabled();

    // A failure stays in the dialog with a line saying so, even when the page gives no message.
    rerender(
      <Providers>
        <ConfirmDialog open onOpenChange={onOpenChange} title='اعتماد الفاتورة' body='—' confirmLabel='اعتماد' onConfirm={() => Promise.reject(new Error('423'))} />
      </Providers>,
    );
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'اعتماد' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('تعذّر تنفيذ الإجراء');
  });

  it('the dialog gives the focus back to what opened it', async () => {
    function Page() {
      const [open, setOpen] = useState(false);
      return (
        <>
          <button onClick={() => setOpen(true)}>ترحيل قيد</button>
          <ConfirmDialog open={open} onOpenChange={setOpen} title='ترحيل القيد' body='—' confirmLabel='ترحيل' onConfirm={() => {}} />
        </>
      );
    }
    render(
      <Providers>
        <Page />
      </Providers>,
    );
    const opener = screen.getByRole('button', { name: 'ترحيل قيد' });
    opener.focus();
    fireEvent.click(opener);
    await screen.findByRole('alertdialog');
    fireEvent.keyDown(document.activeElement!, { key: 'Escape' });
    await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
    expect(opener).toHaveFocus();
  });

  it('the toast is announced politely', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    try {
      render(<Providers>{null}</Providers>);
      act(() => toast.show({ message: 'حُفظت المسودة' }));
      const region = await screen.findByRole('status');
      expect(region).toHaveAttribute('aria-live', 'polite');
      await waitFor(() => expect(region).toHaveTextContent('حُفظت المسودة'));
      // It closes by itself after a few seconds.
      expect(screen.getAllByText('حُفظت المسودة').length).toBeGreaterThan(0);
      await act(async () => vi.advanceTimersByTime(6000));
      await waitFor(() => expect(screen.queryAllByText('حُفظت المسودة')).toHaveLength(0));
    } finally {
      vi.useRealTimers();
    }
  });
});
