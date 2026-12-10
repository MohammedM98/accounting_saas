import { DirectionProvider } from '@radix-ui/react-direction';
import { MutationCache, QueryClient, QueryClientProvider } from '@tanstack/react-query';
import i18n from 'i18next';
import { useState, type ReactNode } from 'react';
import { I18nextProvider, initReactI18next } from 'react-i18next';
import { Toaster } from '@/components/shared/toast';
import * as Tooltip from '@/components/ui/tooltip';
import { ThemeProvider } from '@/hooks/use-theme';
import ar from '@/locales/ar.json';

// Arabic is the only language (C1).
void i18n.use(initReactI18next).init({
  lng: 'ar',
  fallbackLng: 'ar',
  resources: { ar: { translation: ar } },
  interpolation: { escapeValue: false },
  initAsync: false,
});

// A client error (4xx) is an answer, not a failure: it is never retried.
function retry(failureCount: number, error: unknown) {
  const status = (error as { status?: unknown } | null)?.status;
  if (typeof status === 'number' && status >= 400 && status < 500) return false;
  return failureCount < 2;
}

export function createQueryClient() {
  const client: QueryClient = new QueryClient({
    defaultOptions: { queries: { retry }, mutations: { retry: false } },
    // A write refused because the subscription ended while the page was open (V-33): the shell reads
    // `GET /api/v1/me` again, so its read-only banner shows and the write buttons hide. The form keeps
    // what was typed, with the refusal at its top.
    mutationCache: new MutationCache({
      onError: (error) => {
        if ((error as { status?: unknown }).status === 423) void client.invalidateQueries({ queryKey: ['me'] });
      },
    }),
  });
  return client;
}

export function Providers({ children }: { children: ReactNode }) {
  const [queryClient] = useState(createQueryClient);
  return (
    <I18nextProvider i18n={i18n}>
      <QueryClientProvider client={queryClient}>
        <DirectionProvider dir='rtl'>
          {/* What the starter's layout put around every page: the theme and the tooltips' provider. */}
          <ThemeProvider>
            <Tooltip.Provider>
              {children}
              {/* The one place toasts appear (PK-00-P4-13). */}
              <Toaster />
            </Tooltip.Provider>
          </ThemeProvider>
        </DirectionProvider>
      </QueryClientProvider>
    </I18nextProvider>
  );
}
