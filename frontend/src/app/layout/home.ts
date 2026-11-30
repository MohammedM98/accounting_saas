import { holds, type Me } from '@/lib/permissions';
import { companyNavigation } from './navigation';

/** Where `/` sends the user (screens S1, point 12): the first item of the navigation they may open. */
export function homeOf(me: Me): string {
  if (me.user.is_platform_owner) return '/platform';
  // Every role holds at least one item (S1-06 part 4); "حسابي" is the fallback for a role with none.
  return companyNavigation.find((entry) => holds(me, entry.ability))?.to ?? '/account';
}
