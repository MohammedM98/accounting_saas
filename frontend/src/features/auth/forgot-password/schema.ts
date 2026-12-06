import type { TFunction } from 'i18next';
import { z } from 'zod';

// The one field of S1-03 part 2. Only "required" is checked here; the server answers a malformed email.

export function forgotPasswordSchema(t: TFunction) {
  return z.object({
    email: z.string().trim().min(1, t('auth.forgot.emailRequired')),
  });
}

export type ForgotPasswordValues = z.infer<ReturnType<typeof forgotPasswordSchema>>;
