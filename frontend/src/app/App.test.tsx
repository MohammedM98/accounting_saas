import { useDirection } from '@radix-ui/react-direction';
import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import ar from '@/locales/ar.json';
import indexHtml from '../../index.html?raw';
import { App } from './App';
import { createQueryClient, Providers } from './providers';
import { createAppRouter } from './router';

function DirectionProbe() {
  return <output data-testid='dir'>{useDirection()}</output>;
}

describe('App', () => {
  it('renders in Arabic, right to left', async () => {
    expect(indexHtml).toMatch(/<html lang="ar" dir="rtl">/);

    render(<App router={createAppRouter('memory')} />);
    expect(await screen.findByRole('heading', { level: 1 })).toHaveTextContent(ar.app.name);

    render(
      <Providers>
        <DirectionProbe />
      </Providers>,
    );
    expect(screen.getByTestId('dir')).toHaveTextContent('rtl');
  });

  it('does not retry a 4xx answer, and retries a server failure', () => {
    const retry = createQueryClient().getDefaultOptions().queries?.retry;
    if (typeof retry !== 'function') throw new Error('retry is not a function');
    expect(retry(0, Object.assign(new Error(), { status: 404 }))).toBe(false);
    expect(retry(0, Object.assign(new Error(), { status: 422 }))).toBe(false);
    expect(retry(0, Object.assign(new Error(), { status: 500 }))).toBe(true);
    expect(retry(2, Object.assign(new Error(), { status: 500 }))).toBe(false);
  });
});
