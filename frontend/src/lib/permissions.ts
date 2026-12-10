import { useQuery } from '@tanstack/react-query';
import { api } from './api';

/** The abilities of conventions C5. */
export type Ability =
  | 'users.manage'
  | 'roles.view'
  | 'branches.manage'
  | 'settings.manage'
  | 'subscription.manage'
  | 'data.export'
  | 'audit.view'
  | 'data.import'
  | 'accounts.manage'
  | 'cost-centers.manage'
  | 'currencies.manage'
  | 'periods.manage'
  | 'periods.lock'
  | 'taxes.manage'
  | 'cash-accounts.manage'
  | 'journal.create'
  | 'journal.post'
  | 'journal.reverse'
  | 'vouchers.reverse'
  | 'partners.manage'
  | 'invoices.create'
  | 'invoices.approve'
  | 'vouchers.create'
  | 'vouchers.post'
  | 'cheques.manage'
  | 'accounts.view'
  | 'journal.view'
  | 'partners.view'
  | 'invoices.view'
  | 'vouchers.view'
  | 'cheques.view'
  | 'reports.view';

export type RoleKey = 'owner' | 'accountant' | 'data_entry' | 'viewer';

/** `data` of `GET /api/v1/me` (screens S1-06, part 5). Moments are UTC strings; dates `YYYY-MM-DD`. */
export type Me = {
  user: {
    id: number;
    name: string;
    email: string;
    phone: string | null;
    branch_id: number | null;
    /** The default branch, null when none and for the platform owner (decision 57). */
    branch: { id: number; name: string } | null;
    is_owner: boolean;
    is_platform_owner: boolean;
    email_verified_at: string | null;
    two_factor_enabled: boolean;
    /** When two-factor was turned on, a UTC moment; null while it is off (decision 58). */
    two_factor_enabled_at: string | null;
    /** Null for the platform owner, who has no company role. */
    role: { key: RoleKey; name_ar: string } | null;
  };
  abilities: Ability[];
  company: {
    id: number;
    name: string;
    base_currency_code: string;
    timezone: string;
    status: 'active' | 'suspended';
  } | null;
  subscription: {
    status: 'trial' | 'active' | 'expired' | 'suspended';
    trial_ends_at: string | null;
    current_period_ends_at: string | null;
    /** The last covered day, `Y-m-d` in the company's time zone (PK-10-FX-01): the date every screen shows. */
    ends_on: string | null;
    /** The day of the suspension, `Y-m-d` in the company's time zone. */
    suspended_on: string | null;
    trial_days_left: number | null;
  } | null;
  read_only: boolean;
  require_two_factor: boolean;
  /** What every printed document carries, for every user of the company (decision 45); null for the platform owner. */
  company_header: {
    name: string;
    legal_name: string | null;
    tax_number: string | null;
    address: string | null;
    phone: string | null;
    email: string | null;
    has_logo: boolean;
  } | null;
};

export const meQueryKey = ['me'] as const;

export function useMe() {
  return useQuery({
    queryKey: meQueryKey,
    queryFn: () => api.get<{ data: Me }>('/api/v1/me'),
    select: (answer) => answer.data,
  });
}

/** True when the signed-in user's role holds the ability: what opens a screen. */
export function holds(me: Me | undefined, ability: Ability): boolean {
  return me?.abilities.includes(ability) ?? false;
}

// What a read-only company keeps beyond reading (V-33): the subscription routes and export.
const OPEN_WHEN_READ_ONLY: readonly Ability[] = ['subscription.manage', 'data.export'];

/**
 * True when the user may do the action: the role holds the ability and, for a read-only company,
 * the ability only reads. Every write button asks this, so a read-only company hides them in one
 * place. The server still checks every call (SB-02).
 */
export function can(me: Me | undefined, ability: Ability): boolean {
  if (!me || !holds(me, ability)) return false;
  return !me.read_only || ability.endsWith('.view') || OPEN_WHEN_READ_ONLY.includes(ability);
}

/** `can(ability)` for the signed-in user: false until `GET /api/v1/me` has answered. */
export function useCan() {
  const { data } = useMe();
  return (ability: Ability) => can(data, ability);
}
