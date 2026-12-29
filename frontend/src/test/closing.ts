import { act, fireEvent, screen, waitFor, within } from '@testing-library/react';
import { expect, onTestFinished, vi } from 'vitest';

/**
 * Gives a question (ConfirmDialog) the closing animation jsdom does not have. Called before the question
 * opens, it returns `cancel(name)`: the question names the record, "إلغاء" is chosen, it still says the same
 * while it closes and its confirm button does nothing any more, and the animation ends, after which the dialog gives the focus back, as in a browser.
 */
export function slowQuestion(): (name: string) => Promise<void> {
  const real = window.getComputedStyle.bind(window);
  // Radix waits for an exit animation whose name differs from the one it opened with; it reads both here.
  const spy = vi.spyOn(window, 'getComputedStyle').mockImplementation((element, pseudo) => {
    const styles = real(element, pseudo);
    const moves = element.getAttribute('role') === 'alertdialog' || element.querySelector(':scope > [role="alertdialog"]');
    return moves ? Object.defineProperty(styles, 'animationName', { configurable: true, get: () => (element.getAttribute('data-state') === 'closed' ? 'exit' : 'enter') }) : styles;
  });
  onTestFinished(() => spy.mockRestore());

  return async (name) => {
    const dialog = await screen.findByRole('alertdialog');
    const words = dialog.textContent;
    expect(words).toContain(name);
    fireEvent.click(within(dialog).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(dialog).toHaveAttribute('data-state', 'closed'));
    // Soft: the test goes on to the focus, so a failure says which of the two is wrong.
    expect.soft(dialog.textContent).toBe(words);
    // The record is kept while the dialog fades: a late click must not run what was just cancelled.
    fireEvent.click(within(dialog).getAllByRole('button', { hidden: true })[0]!);
    expect.soft(within(dialog).getAllByRole('button', { hidden: true })[0]).not.toHaveAttribute('aria-busy', 'true');
    act(() => {
      for (const element of [dialog, dialog.parentElement!]) element.dispatchEvent(Object.assign(new Event('animationend'), { animationName: 'exit' }));
    });
    await waitFor(() => expect(dialog).not.toBeInTheDocument());
  };
}
