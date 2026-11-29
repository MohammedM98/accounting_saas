import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import '@fontsource/ibm-plex-sans-arabic/arabic-400.css';
import '@fontsource/ibm-plex-sans-arabic/arabic-500.css';
import '@fontsource/ibm-plex-sans-arabic/arabic-600.css';
import '@fontsource/ibm-plex-sans-arabic/latin-400.css';
import '@fontsource/ibm-plex-sans-arabic/latin-500.css';
import '@fontsource/ibm-plex-sans-arabic/latin-600.css';
import './styles/globals.css';
import { DirectionProvider } from '@radix-ui/react-direction';
import * as Tooltip from '@/components/ui/tooltip';
import SalesInvoicesPage from '@/features/sales-invoices/page';

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <DirectionProvider dir='rtl'>
      <Tooltip.Provider>
        <SalesInvoicesPage />
      </Tooltip.Provider>
    </DirectionProvider>
  </StrictMode>,
);
