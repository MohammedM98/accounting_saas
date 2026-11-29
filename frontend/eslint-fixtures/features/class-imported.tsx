// A class the check cannot read where it is used (imported, computed, forwarded) is refused.
import { routes } from '@/app/router';

export function Box() {
  return <div className={String(routes.length)}>x</div>;
}
