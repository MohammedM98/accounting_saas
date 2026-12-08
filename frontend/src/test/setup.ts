import '@testing-library/jest-dom/vitest';
import { cleanup } from '@testing-library/react';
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
