import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { Providers } from '@/app/providers';
import * as Button from '@/components/ui/button';
import { StateBlock } from './state-block';

describe('StateBlock', () => {
  it('shows loading, empty and error with retry', () => {
    const { unmount } = render(
      <Providers>
        <StateBlock state='loading' shape='list' />
      </Providers>,
    );
    // Loading: a skeleton in the page's shape, busy for a screen reader.
    const loading = screen.getByTestId('state-loading');
    expect(loading).toHaveAttribute('aria-busy', 'true');
    expect(loading).toHaveAttribute('data-shape', 'list');
    expect(screen.getByText('جارٍ التحميل')).toBeInTheDocument();
    unmount();

    // Empty: its text and its next action.
    const { unmount: unmountEmpty } = render(
      <Providers>
        <StateBlock state='empty' text='لا توجد فواتير بعد' action={<Button.Root>فاتورة جديدة</Button.Root>} />
      </Providers>,
    );
    expect(screen.getByText('لا توجد فواتير بعد')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'فاتورة جديدة' })).toBeInTheDocument();
    unmountEmpty();

    // Error: the message and a real retry button, busy while the request runs again.
    const onRetry = vi.fn();
    const { rerender } = render(
      <Providers>
        <StateBlock state='error' message='تعذّر تحميل القائمة' onRetry={onRetry} />
      </Providers>,
    );
    expect(screen.getByRole('alert')).toHaveTextContent('تعذّر تحميل القائمة');
    fireEvent.click(screen.getByRole('button', { name: 'إعادة المحاولة' }));
    expect(onRetry).toHaveBeenCalledTimes(1);
    rerender(
      <Providers>
        <StateBlock state='error' message='تعذّر تحميل القائمة' onRetry={onRetry} retrying />
      </Providers>,
    );
    expect(screen.getByRole('button', { name: 'إعادة المحاولة' })).toHaveAttribute('aria-busy', 'true');
    expect(screen.getByRole('button', { name: 'إعادة المحاولة' })).toBeDisabled();
  });

  it('draws a skeleton for each shape', () => {
    for (const shape of ['list', 'form', 'document', 'report', 'tree', 'cards'] as const) {
      const { unmount } = render(
        <Providers>
          <StateBlock state='loading' shape={shape} />
        </Providers>,
      );
      expect(screen.getByTestId('state-loading')).toHaveAttribute('data-shape', shape);
      unmount();
    }
  });
});
