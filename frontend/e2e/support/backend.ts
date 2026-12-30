import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

// docs/tests.md section 8: the specs that use the real backend start each file on a fresh database
// seeded as the demo company, and an empty cache, so the limiters of SB-05 (five registrations an
// hour from one address) start from nothing. The backend itself (`php artisan serve`) keeps running.
const BACKEND = fileURLToPath(new URL('../../../backend', import.meta.url));

export function resetBackend(): void {
  // Only a database kept for these specs is emptied, never the dev database of backend/.env.
  if (!process.env.DB_DATABASE?.endsWith('_e2e')) {
    throw new Error('Set DB_DATABASE=accounting_e2e for the backend and for Playwright (docs/tests.md section 8).');
  }
  artisan('migrate:fresh', '--seed', '--force');
  clearLimits();
}

/**
 * An empty cache, so the limiters of SB-05 count from nothing again: a spec whose one user makes in seconds
 * the calls a person spreads over minutes (120 a minute) asks for it before each test. The limits stay as they are.
 */
export function clearLimits(): void {
  artisan('cache:clear');
}

function artisan(...args: string[]): void {
  execFileSync('php', ['artisan', ...args], { cwd: BACKEND, stdio: 'pipe' });
}
