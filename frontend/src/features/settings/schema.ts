import type { TFunction } from 'i18next';
import { z } from 'zod';
import type { Settings } from './api';

// The company data tab of S1-12 part 2, by the limits of `UpdateSettingsRequest` and `SettingKeys`
// (decision 69). An empty optional field is sent as null, which the server stores as null. The email
// check lets an Arabic domain through, as the server's rule does.

const optional = (max: number, long: string) =>
  z
    .string()
    .trim()
    .max(max, long)
    .transform((value) => value || null);

export function companySchema(t: TFunction) {
  const m = (key: string) => t(`settings.company.${key}`);
  return z.object({
    company: z.object({
      name: z.string().trim().min(1, m('nameRequired')).max(150, m('nameLong')),
      legal_name: optional(200, m('legalNameLong')),
      tax_number: optional(30, m('taxNumberLong')),
      base_currency_code: z.string().min(1),
    }),
    settings: z.object({
      company_address: optional(500, m('addressLong')),
      company_phone: optional(30, m('phoneLong')),
      company_email: z
        .string()
        .trim()
        .max(191, m('emailLong'))
        .refine((email) => email === '' || z.email({ pattern: z.regexes.unicodeEmail }).safeParse(email).success, m('emailInvalid'))
        .transform((email) => email || null),
      invoice_footer: optional(500, m('footerLong')),
    }),
  });
}

export type CompanyForm = z.input<ReturnType<typeof companySchema>>;
export type CompanyValues = z.output<ReturnType<typeof companySchema>>;

/** The form's values from the server's answer: a null becomes an empty field. */
export function companyForm({ company, settings }: Settings): CompanyForm {
  return {
    company: { name: company.name, legal_name: company.legal_name ?? '', tax_number: company.tax_number ?? '', base_currency_code: company.base_currency_code },
    settings: {
      company_address: settings.company_address ?? '',
      company_phone: settings.company_phone ?? '',
      company_email: settings.company_email ?? '',
      invoice_footer: settings.invoice_footer ?? '',
    },
  };
}

/** The defaults tab of S1-12 part 2: the two default taxes (an id, or none), the first month and the switch. */
export const defaultsSchema = z.object({
  settings: z.object({
    default_sales_tax_id: z.number().int().nullable(),
    default_purchase_tax_id: z.number().int().nullable(),
    fiscal_year_start_month: z.number().int().min(1).max(12),
    require_two_factor: z.boolean(),
  }),
});

export type DefaultsValues = z.output<typeof defaultsSchema>;

export function defaultsForm({ settings }: Settings): DefaultsValues {
  const { default_sales_tax_id, default_purchase_tax_id, fiscal_year_start_month, require_two_factor } = settings;
  return { settings: { default_sales_tax_id, default_purchase_tax_id, fiscal_year_start_month, require_two_factor } };
}
