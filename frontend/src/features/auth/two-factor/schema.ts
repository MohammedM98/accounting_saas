import type { TFunction } from 'i18next';
import { z } from 'zod';

// The field of S1-05 part 2, in its two modes. The code is six digits once spaces are taken out, so a
// code pasted as "123 456" is one value (part 7); a recovery code is only required, the server checks it.

export type ChallengeField = 'code' | 'recovery_code';

export function challengeSchema(t: TFunction, field: ChallengeField) {
  const value =
    field === 'code'
      ? z
          .string()
          .transform((typed) => typed.replace(/\s/g, ''))
          .pipe(z.string().min(1, t('auth.twoFactor.codeRequired')).regex(/^\d{6}$/, t('auth.twoFactor.codeDigits')))
      : z.string().trim().min(1, t('auth.twoFactor.recoveryRequired'));
  return z.object({ value });
}

export type ChallengeValues = z.infer<ReturnType<typeof challengeSchema>>;
