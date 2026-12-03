import type { TFunction } from 'i18next';
import { z } from 'zod';

// The fields of S1-02 part 2, in the shape of `POST /api/v1/register`. Only "required" and the equal
// confirmation are checked here; the server answers the rest (lengths, email, SB-07, V-32).

export const CURRENCIES = ['ILS', 'USD', 'JOD'] as const;

export function registerSchema(t: TFunction) {
  const required = (key: string) => z.string().trim().min(1, t(`auth.register.${key}`));
  return z.object({
    company: z.object({
      name: required('companyNameRequired'),
      legal_name: z.string(),
      tax_number: z.string(),
      base_currency_code: z.enum(CURRENCIES),
    }),
    user: z
      .object({
        name: required('ownerNameRequired'),
        email: required('emailRequired'),
        phone: z.string(),
        password: z.string().min(1, t('auth.register.passwordRequired')),
        password_confirmation: z.string().min(1, t('auth.register.confirmationRequired')),
      })
      .refine((user) => !user.password_confirmation || user.password === user.password_confirmation, {
        message: t('auth.register.mismatch'),
        path: ['password_confirmation'],
      }),
  });
}

export type RegisterValues = z.infer<ReturnType<typeof registerSchema>>;
