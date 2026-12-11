import '@testing-library/jest-dom/vitest';
import { cleanup, configure } from '@testing-library/react';
import { setupServer } from 'msw/node';
import { afterAll, afterEach, beforeAll } from 'vitest';
import { handlers } from './mocks/handlers';

// jsdom has no ResizeObserver and no element scrolling; the tab indicators (use-tab-observer) use both.
globalThis.ResizeObserver ??= class {
  observe() {}
  unobserve() {}
  disconnect() {}
};
Element.prototype.scrollTo ??= () => {};

// findBy* and waitFor wait 5 s, not the library's 1 s: a screen's first render on a cold CI worker
// (its lazy route, the providers, the first mocked answer) was seen at 1.16 s (PK-06-FX-02). A longer
// wait changes no assertion: it only lets a slow, correct render arrive.
configure({ asyncUtilTimeout: 5000 });

// The API mock (src/test/mocks/); a request with no handler fails the test.
export const server = setupServer(...handlers);

beforeAll(() => server.listen({ onUnhandledFrame: 'error' }));
afterEach(() => {
  cleanup();
  server.resetHandlers();
});
// TanStack Query sends its last notifications on a setTimeout(0); let them run before the file's
// jsdom is torn down, or one lands on a closed window ("window is not defined", seen on CI).
afterAll(async () => {
  server.close();
  await new Promise((resolve) => setTimeout(resolve, 0));
});
