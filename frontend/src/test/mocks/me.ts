import type { Ability, Me } from '@/lib/permissions';

// One `GET /api/v1/me` answer per role, and one for a read-only company (screens S1-06, part 5).
// `company_header` is null for the platform owner, who has no company.
// Abilities per role from conventions C5. `subscription` as PK-10 serves it: a paid period for the
// company roles, so no banner shows; `trial_days_left` is a trial's only.

const dataEntry: Ability[] = [
  'invoices.create',
  'invoices.approve',
  'vouchers.create',
  'vouchers.post',
  'cheques.manage',
  'partners.view',
  'invoices.view',
  'vouchers.view',
  'cheques.view',
];

const viewer: Ability[] = [
  'accounts.view',
  'journal.view',
  'partners.view',
  'invoices.view',
  'vouchers.view',
  'cheques.view',
  'reports.view',
];

const accountant: Ability[] = [
  ...new Set<Ability>([
    'audit.view',
    'data.import',
    'accounts.manage',
    'cost-centers.manage',
    'currencies.manage',
    'periods.manage',
    'periods.lock',
    'taxes.manage',
    'cash-accounts.manage',
    'journal.create',
    'journal.post',
    'journal.reverse',
    'vouchers.reverse',
    'partners.manage',
    ...dataEntry,
    ...viewer,
  ]),
];

const owner: Ability[] = [
  'users.manage',
  'roles.view',
  'branches.manage',
  'settings.manage',
  'subscription.manage',
  'data.export',
  ...accountant,
];

const company: NonNullable<Me['company']> = {
  id: 1,
  name: 'شركة النور للتجارة',
  base_currency_code: 'ILS',
  timezone: 'Asia/Hebron',
  status: 'active',
};

function user(id: number, name: string, role: NonNullable<Me['user']['role']>): Me['user'] {
  return {
    id,
    name,
    email: `${role.key.replace('_', '-')}@example.test`,
    phone: '0599000000',
    branch_id: null,
    branch: null,
    is_owner: role.key === 'owner',
    is_platform_owner: false,
    email_verified_at: '2026-11-01T08:00:00.000000Z',
    two_factor_enabled: false,
    two_factor_enabled_at: null,
    role,
  };
}

function answer(me: Me): { data: Me } {
  return { data: me };
}

// The print header every user of the company reads (decision 45), as the settings mock holds it.
const companyHeader: NonNullable<Me['company_header']> = {
  name: 'شركة النور للتجارة',
  legal_name: 'شركة النور للتجارة م.خ.م',
  tax_number: '562871234',
  address: 'رام الله، شارع الإرسال، عمارة الريان، الطابق الثالث',
  phone: '022985544',
  email: 'info@alnoor.ps',
  has_logo: true,
};

const companyMe = (u: Me['user'], abilities: Ability[]): Me => ({
  user: u,
  abilities,
  company,
  subscription: { status: 'active', trial_ends_at: null, current_period_ends_at: '2027-11-30T22:00:00Z', ends_on: '2027-11-30', suspended_on: null, trial_days_left: null },
  read_only: false,
  require_two_factor: false,
  company_header: companyHeader,
});

export const meAnswers = {
  owner: answer(companyMe(user(1, 'سامر خليل', { key: 'owner', name_ar: 'مالك' }), owner)),
  accountant: answer(companyMe(user(2, 'ليلى حداد', { key: 'accountant', name_ar: 'محاسب' }), accountant)),
  data_entry: answer(companyMe(user(3, 'رامي عودة', { key: 'data_entry', name_ar: 'مدخل بيانات' }), dataEntry)),
  viewer: answer(companyMe(user(4, 'هبة ناصر', { key: 'viewer', name_ar: 'مشاهد' }), viewer)),
  platform_owner: answer({
    user: {
      id: 100,
      name: 'مالك المنصة',
      email: 'platform@example.test',
      phone: null,
      branch_id: null,
      branch: null,
      is_owner: false,
      is_platform_owner: true,
      email_verified_at: '2026-01-01T08:00:00.000000Z',
      two_factor_enabled: true,
      two_factor_enabled_at: '2026-01-02T08:00:00.000000Z',
      role: null,
    },
    abilities: [],
    company: null,
    subscription: null,
    read_only: false,
    require_two_factor: false,
    company_header: null,
  }),
  // The owner of a company whose subscription expired: read-only (V-33).
  read_only: answer({
    ...companyMe(user(1, 'سامر خليل', { key: 'owner', name_ar: 'مالك' }), owner),
    subscription: {
      status: 'expired',
      trial_ends_at: '2026-10-15T00:00:00.000000Z',
      current_period_ends_at: '2026-11-15T00:00:00.000000Z',
      ends_on: '2026-11-15',
      suspended_on: null,
      trial_days_left: null,
    },
    read_only: true,
  }),
} satisfies Record<string, { data: Me }>;

export type MeAnswer = keyof typeof meAnswers;
