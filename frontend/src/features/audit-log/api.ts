import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';

// The calls of S1-13 part 5. The list is DataTable's (`GET /api/v1/audit-logs`, paged and filtered on
// the server); the user filter reads the company's users, which `audit.view` may list as id and name.

/** A row of `GET /api/v1/audit-logs`. `created_at` is a UTC moment; the values are as the server stored them. */
export type AuditRow = {
  id: number;
  created_at: string;
  event: string;
  auditable_type: string | null;
  auditable_id: number | null;
  label: string | null;
  user: { id: number; name: string } | null;
  ip_address: string | null;
  user_agent: string | null;
  old_values: Record<string, unknown> | null;
  new_values: Record<string, unknown> | null;
};

export const auditLogsQueryKey = ['audit-logs'] as const;

/** The 14 values of `audit_logs.event`, the event filter's choices. */
export const EVENTS = ['created', 'updated', 'deleted', 'posted', 'reversed', 'approved', 'locked', 'unlocked', 'closed', 'login', 'login_failed', 'logout', 'exported', 'imported'] as const;

const USERS = `/api/v1/users?${new URLSearchParams({ per_page: '100', sort: 'name' })}`;

/** The user filter's choices: every user of the company, by name (decision 77). */
export function useAuditUsers() {
  return useQuery({
    queryKey: ['users', 'audit-filter'],
    queryFn: () => api.get<{ data: { id: number; name: string }[] }>(USERS),
    select: (answer) => answer.data,
  });
}
