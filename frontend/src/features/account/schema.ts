import type { TFunction } from 'i18next';
import { z } from 'zod';
import { resetPasswordSchema } from '../auth/reset-password/schema';

// The fields of S1-07 part 2 for the profile and the password tabs. The name and the phone follow
// `UpdateProfileRequest` (150 and 30 characters); an empty phone is sent as null. The new password and
// its confirmation are S1-04's (the SB-07 rule and the 72-byte limit, checked before sending); the
// current password is only required here, the server checks it (decision 54).

export function profileSchema(t: TFunction) {
  return z.object({
    name: z.string().trim().min(1, t('account.profile.nameRequired')).max(150, t('account.profile.nameLong')),
    phone: z
      .string()
      .trim()
      .max(30, t('account.profile.phoneLong'))
      .transform((phone) => phone || null),
  });
}

export function passwordSchema(t: TFunction) {
  return z.object({ current_password: z.string().min(1, t('account.password.currentRequired')) }).and(resetPasswordSchema(t));
}

export type ProfileForm = z.input<ReturnType<typeof profileSchema>>;
export type ProfileValues = z.output<ReturnType<typeof profileSchema>>;
export type PasswordValues = z.infer<ReturnType<typeof passwordSchema>>;
