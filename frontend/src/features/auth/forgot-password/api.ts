import { useMutation } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { ForgotPasswordValues } from './schema';

// The call of S1-03 part 5: the CSRF cookie and `POST /api/v1/forgot-password` (lib/api fetches the
// cookie before the first write). The answer is `sent: true` whether or not the email is registered.

export function useSendResetLink() {
  return useMutation({
    mutationFn: (values: ForgotPasswordValues) => api.post<{ data: { sent: true } }>('/api/v1/forgot-password', values),
  });
}
