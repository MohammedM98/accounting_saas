/// <reference types="msw/vite/client" />
import { http, passthrough } from 'msw';
import { handlers } from '@/test/mocks/handlers';

// The mocked API in the browser, for the dev pages only (conventions C6): the same MSW handlers as
// the tests. Imported only from the dev routes, so a production build has neither it nor the worker.
// It answers only while a dev page is open: once the tab moves to a real screen, every request
// goes to the real API.
const onlyOnDevPages = http.all('*', () => (window.location.pathname.startsWith('/dev/') ? undefined : passthrough()));

let started: Promise<void> | null = null;

export function startMockApi(): Promise<void> {
  started ??= (async () => {
    const { network } = await import('virtual:msw');
    network.configure({ handlers: [onlyOnDevPages, ...handlers] });
    await network.enable();
  })();
  return started;
}
