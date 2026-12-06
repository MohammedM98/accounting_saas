import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { Ability, RoleKey } from '@/lib/permissions';

// The one call of S1-10 part 5, also the role select of S1-08 and S1-09.

/** A row of `GET /api/v1/roles`: the role's abilities in the order of conventions C5; `users_count` counts active users. */
export type Role = { id: number; key: RoleKey; name_ar: string; is_system: boolean; abilities: Ability[]; users_count: number };

/** The users' saves and switches read it again: `users_count` counts active users. */
export const rolesQueryKey = ['roles'] as const;

/** `GET /api/v1/roles`: the company's four roles, not paged. */
export function useRoles() {
  return useQuery({
    queryKey: rolesQueryKey,
    queryFn: () => api.get<{ data: Role[] }>('/api/v1/roles'),
    select: (answer) => answer.data,
  });
}
