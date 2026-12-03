import { useMutation, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { meQueryKey, type Me } from '@/lib/permissions';
import type { RegisterValues } from './schema';

// The call of S1-02 part 5: the CSRF cookie and `POST /api/v1/register` (lib/api fetches the cookie
// before the first write), which signs the owner in; then `GET /api/v1/me` for the shell.

export function useRegister() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: async (values: RegisterValues) => {
      await api.post('/api/v1/register', values);
      // Signed in either way: if `/me` fails, the shell shows that failure with its retry.
      await queryClient.fetchQuery({ queryKey: meQueryKey, queryFn: () => api.get<{ data: Me }>('/api/v1/me') }).catch(() => undefined);
    },
  });
}
