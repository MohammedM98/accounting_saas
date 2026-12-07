import type { TFunction } from 'i18next';
import { z } from 'zod';

// The fields of S1-11 part 2, as `StoreBranchRequest` checks them (decision 72): the code up to 20 and
// the name up to 150, both required; the address up to 500 and the phone up to 30, empty sent as null.
// The code being free in the company is the server's check alone.

const optional = (max: number, message: string) =>
  z
    .string()
    .trim()
    .max(max, message)
    .transform((value) => value || null);

export function branchSchema(t: TFunction) {
  return z.object({
    code: z.string().trim().min(1, t('branches.form.codeRequired')).max(20, t('branches.form.codeLong')),
    name: z.string().trim().min(1, t('branches.form.nameRequired')).max(150, t('branches.form.nameLong')),
    address: optional(500, t('branches.form.addressLong')),
    phone: optional(30, t('branches.form.phoneLong')),
  });
}

export type BranchForm = z.input<ReturnType<typeof branchSchema>>;
export type BranchValues = z.output<ReturnType<typeof branchSchema>>;
