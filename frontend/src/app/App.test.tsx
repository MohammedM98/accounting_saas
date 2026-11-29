import { useDirection } from '@radix-ui/react-direction';
import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import ar from '@/locales/ar.json';
import indexHtml from '../../index.html?raw';
import { App } from './App';
import { Providers } from './providers';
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
});
