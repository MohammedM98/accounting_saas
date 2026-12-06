import type { TFunction } from 'i18next';
import { z } from 'zod';
import { resetPasswordSchema } from '@/features/auth/reset-password/schema';

// The fields of S1-09 part 2, as `StoreUserRequest` checks them: the name up to 150, the email up to
// 191, the phone up to 30 (empty is sent as null), a role, and a branch or none. The password and its
// confirmation are S1-04's rule (SB-07 and the 72-byte limit), checked before sending; on edit they are
// left out unless "تعيين كلمة مرور جديدة" opened them. The email being free across the platform (V-32)
// is the server's check alone, as is the email's full form: the browser asks only for something@something.

/** The branch select's value for "بدون فرع": a select item cannot hold an empty value. */
export const NO_BRANCH = 'none';

const details = (t: TFunction) =>
  z.object({
    name: z.string().trim().min(1, t('users.form.nameRequired')).max(150, t('users.form.nameLong')),
    email: z
      .string()
      .trim()
      .min(1, t('users.form.emailRequired'))
      .max(191, t('users.form.emailLong'))
      .regex(/^[^\s@]+@[^\s@]+$/, t('users.form.emailInvalid')),
    phone: z
      .string()
      .trim()
      .max(30, t('users.form.phoneLong'))
      .transform((phone) => phone || null),
    role_id: z.string().min(1, t('users.form.roleRequired')).transform(Number),
    branch_id: z.string().transform((branch) => (branch === NO_BRANCH ? null : Number(branch))),
  });

export function userSchema(t: TFunction, withPassword: boolean) {
  return withPassword ? details(t).and(resetPasswordSchema(t)) : details(t);
}

export type UserForm = z.input<ReturnType<typeof details>> & {
  password: string;
  password_confirmation: string;
};
export type UserValues = z.output<ReturnType<typeof details>> & {
  password?: string;
  password_confirmation?: string;
};
