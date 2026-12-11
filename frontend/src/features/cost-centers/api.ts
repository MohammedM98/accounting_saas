import { useMutation, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { CostCenterValues } from './schema';

// The calls of S2-08 part 5. The tree is DataTable's (`GET /api/v1/cost-centers`, one level per call
// with `filter[parent_id]`, or a flat page of matches with `path` on a search); every write marks
// every level stale, and the pickers' lists of centers, so each shows what the server holds.

/** A row of `GET /api/v1/cost-centers`. */
export type CostCenter = {
  id: number;
  parent_id: number | null;
  code: string;
  name: string;
  is_group: boolean;
  is_active: boolean;
  children_count?: number;
  /** The names of its parents, on a search's matches only. */
  path: string | null;
};

export const costCentersQueryKey = ['cost-centers'] as const;
/** EntityPicker's lists and single reads of centers (the parent picker, S2-06's lines). */
const PICKERS = ['entity-picker', '/api/v1/cost-centers'] as const;

function invalidate(queryClient: ReturnType<typeof useQueryClient>) {
  return Promise.all([queryClient.invalidateQueries({ queryKey: costCentersQueryKey }), queryClient.invalidateQueries({ queryKey: PICKERS })]);
}

/** `POST /api/v1/cost-centers`, or `PUT /api/v1/cost-centers/{id}` with the whole form. */
export function useSaveCostCenter(id: number | undefined) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (values: CostCenterValues) =>
      id === undefined ? api.post<{ data: CostCenter }>('/api/v1/cost-centers', values) : api.put<{ data: CostCenter }>(`/api/v1/cost-centers/${id}`, values),
    onSuccess: () => invalidate(queryClient),
  });
}

export type CostCenterAction = 'deactivate' | 'activate' | 'delete';

/** The row menu's writes; `delete` answers `{"deleted": true}`, the others the center. */
export function useCostCenterAction() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ center, action }: { center: CostCenter; action: CostCenterAction }) =>
      action === 'delete' ? api.delete(`/api/v1/cost-centers/${center.id}`) : api.post(`/api/v1/cost-centers/${center.id}/${action}`),
    onSettled: () => invalidate(queryClient),
  });
}
