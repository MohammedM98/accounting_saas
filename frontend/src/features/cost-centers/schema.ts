import type { TFunction } from 'i18next';
import { z } from 'zod';

// The fields of S2-08 part 2, as `StoreCostCenterRequest` checks them: the code up to 20 and the name
// up to 150, both required; the parent empty for the top level. The parent being a group of the
// company, and the code free in it, are the server's checks alone.

export function costCenterSchema(t: TFunction) {
  return z.object({
    parent_id: z.string().transform((value) => (value ? Number(value) : null)),
    code: z.string().trim().min(1, t('costCenters.form.codeRequired')).max(20, t('costCenters.form.codeLong')),
    name: z.string().trim().min(1, t('costCenters.form.nameRequired')).max(150, t('costCenters.form.nameLong')),
    is_group: z.boolean(),
  });
}

export type CostCenterForm = z.input<ReturnType<typeof costCenterSchema>>;
export type CostCenterValues = z.output<ReturnType<typeof costCenterSchema>>;
