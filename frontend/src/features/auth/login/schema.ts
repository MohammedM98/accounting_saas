import type { TFunction } from 'i18next';
import { z } from 'zod';

// The fields of S1-01 part 2. Only the type and "required" are checked here; the server answers the rest.

export function loginSchema(t: TFunction) {
  return z.object({
    email: z.string().trim().min(1, t('auth.login.emailRequired')),
    password: z.string().min(1, t('auth.login.passwordRequired')),
    remember: z.boolean(),
  });
}

export type LoginValues = z.infer<ReturnType<typeof loginSchema>>;
