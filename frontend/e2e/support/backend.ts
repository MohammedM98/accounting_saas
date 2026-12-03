import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

// docs/tests.md section 8: the specs that use the real backend start each file on a fresh database
// seeded as the demo company, and an empty cache, so the limiters of SB-05 (five registrations an
// hour from one address) start from nothing. The backend itself (`php artisan serve`) keeps running.
const BACKEND = fileURLToPath(new URL('../../../backend', import.meta.url));

export function resetBackend(): void {
  for (const args of [['migrate:fresh', '--seed', '--force'], ['cache:clear']]) {
    execFileSync('php', ['artisan', ...args], { cwd: BACKEND, stdio: 'pipe' });
  }
}
