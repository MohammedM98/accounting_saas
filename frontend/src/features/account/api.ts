import { useMutation, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { meQueryKey, type Me } from '@/lib/permissions';
import type { PasswordValues, ProfileValues } from './schema';

// The calls of S1-07 part 5 for the profile and the password tabs (PK-02-P3-05).

/** `PUT /api/v1/me`: the answer is the user object of `GET /api/v1/me`, put in its place so the top bar shows the new name. */
export function useSaveProfile() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (body: ProfileValues) => api.put<{ data: Me['user'] }>('/api/v1/me', body),
    onSuccess: ({ data: user }) => {
      queryClient.setQueryData<{ data: Me }>(meQueryKey, (answer) => answer && { data: { ...answer.data, user } });
    },
  });
}

/** `PUT /api/v1/me/password`: the server ends every other session of the user (SB-07). */
export function useChangePassword() {
  return useMutation({
    mutationFn: (body: PasswordValues) => api.put<{ data: { changed: true } }>('/api/v1/me/password', body),
  });
}
