import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useMe } from '@/lib/permissions';

// The A4 frame of every printed document (ui-prompts 1.5, Print; screens S2-07, S3-09, S3-15): the
// company header, the title with the number and the state, the body, the footer; `src/styles/print.css`
// gives the page, its margins, "صفحة n من m" at the foot of each page, the table header repeated on
// every page and the totals kept with the last line. On screen it is drawn as a sheet; printing a
// page that holds one prints the sheet alone.
//
// The company header is `company_header` of `GET /api/v1/me` (decision 45), which every signed-in user
// of the company reads: the name, the legal name, the tax number, the address, the phone and the email.
// The logo is `GET /api/v1/settings/logo`, asked for only when `has_logo` is true; a file lost from the
// disk answers 404 and the header is printed without it.

const LOGO = '/api/v1/settings/logo';

export type PrintLayoutProps = {
  /** The document's printed title: "قيد يومية", "فاتورة ضريبية", "سند قبض". */
  title: string;
  /** The document's number, "JE-2026-00042"; a draft has none. */
  number?: string | null;
  /** Its state as a word, a `StatusBadge`. */
  status?: ReactNode;
  /** The document: its information, the parties, the lines, the totals. */
  children: ReactNode;
  /** After the body: the signature lines, the invoice footer. */
  footer?: ReactNode;
};

export function PrintLayout({ title, number, status, children, footer }: PrintLayoutProps) {
  const { t } = useTranslation();
  const me = useMe();
  const [logoFailed, setLogoFailed] = useState(false);

  const company = me.data?.company_header;
  const name = company?.name ?? '';
  const logo = company?.has_logo && !logoFailed ? LOGO : null;
  const lines = [company?.address, company?.phone && <bdi dir='ltr'>{company.phone}</bdi>, company?.email && <bdi dir='ltr'>{company.email}</bdi>].filter(Boolean);

  return (
    <article
      data-print-sheet
      dir='rtl'
      className='mx-auto flex w-full max-w-[210mm] flex-col gap-6 bg-bg-white-0 p-6 text-text-strong-950 shadow-regular-md ring-1 ring-stroke-soft-200 sm:p-10 print:max-w-none print:p-0 print:shadow-none print:ring-0'
    >
      <header className='flex items-start justify-between gap-6 border-b-[3px] border-double border-stroke-sub-300 pb-4'>
        <div className='flex min-w-0 flex-col gap-1'>
          <p className='text-label-lg text-text-strong-950'>{name}</p>
          {company?.legal_name && company.legal_name !== name && <p className='text-paragraph-sm text-text-sub-600'>{company.legal_name}</p>}
          {company?.tax_number && (
            <p className='text-paragraph-sm text-text-sub-600'>
              {t('print.taxNumber')}{' '}
              <span dir='ltr' className='num text-text-strong-950'>
                {company.tax_number}
              </span>
            </p>
          )}
          {lines.length > 0 && (
            <p className='flex flex-wrap gap-x-3 text-paragraph-sm text-text-sub-600'>
              {lines.map((line, i) => (
                <span key={i}>{line}</span>
              ))}
            </p>
          )}
        </div>
        {logo && <img src={logo} alt={t('print.logo', { company: name })} onError={() => setLogoFailed(true)} className='size-16 shrink-0 object-contain' />}
      </header>

      <div className='flex flex-wrap items-baseline justify-between gap-x-6 gap-y-2'>
        <h1 className='text-title-h5 text-text-strong-950'>
          {title}
          {number && (
            <>
              {' '}
              <span dir='ltr' className='num whitespace-nowrap'>
                {number}
              </span>
            </>
          )}
        </h1>
        {status}
      </div>

      <div className='flex flex-col gap-6'>{children}</div>

      {footer && <footer className='border-t border-stroke-soft-200 pt-4'>{footer}</footer>}
    </article>
  );
}
