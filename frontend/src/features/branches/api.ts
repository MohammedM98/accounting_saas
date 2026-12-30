import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { BranchValues } from './schema';

// The calls of S1-11 part 5. The list is DataTable's (`GET /api/v1/branches`, paged, sorted and
// filtered on the server); the shell's switch and S1-09 read the active branches in one call
// (decision 74). Every write marks both stale, so each shows what the server holds.

/** A row of `GET /api/v1/branches`. */
export type Branch = {
  id: number;
  code: string;
  name: string;
  address: string | null;
  phone: string | null;
  is_default: boolean;
  is_active: boolean;
};

/** The branch select's value for «بلا فرع» on a document form: a select item cannot hold an empty value. */
export const NO_BRANCH = 'none';

/** The branch a new document proposes, when it is an active one; otherwise none, so the select never hides what is sent. */
export const proposedBranch = (branches: Branch[], id: number | null) => (id !== null && branches.some((branch) => branch.id === id) ? String(id) : NO_BRANCH);

export const branchesQueryKey = ['branches'] as const;

const ACTIVE = `/api/v1/branches?${new URLSearchParams({ 'filter[is_active]': '1', per_page: '100', sort: 'name' })}`;

/** The active branches, by name: the shell's branch switch and the "الفرع الافتراضي" select of S1-09. */
export function useActiveBranches(enabled = true) {
  return useQuery({
    queryKey: [...branchesQueryKey, 'active'],
    queryFn: () => api.get<{ data: Branch[] }>(ACTIVE),
    select: (answer) => answer.data,
    enabled,
  });
}

/** `POST /api/v1/branches`, or `PUT /api/v1/branches/{id}` with the whole form. */
export function useSaveBranch(id: number | undefined) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (values: BranchValues) =>
      id === undefined ? api.post<{ data: Branch }>('/api/v1/branches', values) : api.put<{ data: Branch }>(`/api/v1/branches/${id}`, values),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: branchesQueryKey }),
  });
}

export type BranchAction = 'make-default' | 'deactivate' | 'activate' | 'delete';

/** The row menu's actions; `delete` answers `{"deleted": true}`, the others the branch. */
export function useBranchAction() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ branch, action }: { branch: Branch; action: BranchAction }) =>
      action === 'delete' ? api.delete(`/api/v1/branches/${branch.id}`) : api.post(`/api/v1/branches/${branch.id}/${action}`),
    onSettled: () => queryClient.invalidateQueries({ queryKey: branchesQueryKey }),
  });
}
