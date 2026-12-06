import type { TFunction } from 'i18next';
import { z } from 'zod';

// The two passwords of S1-04 part 2. The password rule of SB-07 (`PasswordRule`: at least 10
// characters with letters and numbers, at most 72 bytes) and the equal confirmation are checked here
// before sending, because every reset try counts toward the limiter (decision 52). The server checks
// them again, and the breached-password check is the server's alone.

const MAX_BYTES = 72;

export function resetPasswordSchema(t: TFunction) {
  return z
    .object({
      password: z
        .string()
        .min(1, t('auth.reset.passwordRequired'))
        .refine((value) => new TextEncoder().encode(value).length <= MAX_BYTES, t('auth.reset.tooLong'))
        .refine((value) => [...value].length >= 10 && /\p{L}/u.test(value) && /\p{N}/u.test(value), t('auth.reset.weak')),
      password_confirmation: z.string().min(1, t('auth.reset.confirmationRequired')),
    })
    .refine((values) => !values.password_confirmation || values.password === values.password_confirmation, {
      message: t('auth.reset.mismatch'),
      path: ['password_confirmation'],
    });
}

export type ResetPasswordValues = z.infer<ReturnType<typeof resetPasswordSchema>>;
