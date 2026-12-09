import type { TFunction } from 'i18next';
import { z } from 'zod';

// The fields of S2-04's new-year dialog, as `POST /api/v1/fiscal-years` takes them. The server checks
// the range (V-05: the first of a month to a month's end, 1 to 12 months), the overlap and a name taken,
// and its 422 answers them beside the field (ui-prompts 1.4).

export function yearSchema(t: TFunction) {
  const date = z.string().min(1, t('fiscalYears.form.dateRequired'));
  return z.object({
    name: z.string().trim().min(1, t('fiscalYears.form.nameRequired')).max(20, t('fiscalYears.form.nameLong')),
    start_date: date,
    end_date: date,
  });
}

export type YearForm = z.input<ReturnType<typeof yearSchema>>;
export type YearValues = z.output<ReturnType<typeof yearSchema>>;
