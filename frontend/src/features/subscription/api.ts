import { useMutation, useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { Money } from '@/lib/money';

// The calls of S5-01 part 5 (PK-10-P3-04, decision 108). The page comes whole in one answer: every number
// on it (days left, usage) is the server's. The request writes nothing, so it marks nothing stale.

export type SubscriptionStatus = 'trial' | 'active' | 'expired' | 'suspended';
export type BillingCycle = 'monthly' | 'yearly';

export type Plan = {
  id: number;
  code: string;
  name_ar: string;
  price_monthly: Money;
  price_yearly: Money;
  currency_code: string;
  max_users: number | null;
  max_branches: number | null;
  trial_days: number;
};

export type SubscriptionPage = {
  current: {
    status: SubscriptionStatus;
    billing_cycle: BillingCycle | null;
    starts_at: string;
    trial_ends_at: string | null;
    current_period_ends_at: string | null;
    suspended_at: string | null;
    /** The last covered day and the suspension day, `Y-m-d` in the company's time zone: the dates shown. */
    ends_on: string | null;
    suspended_on: string | null;
    /** A trial's only (as `GET /api/v1/me`). */
    trial_days_left: number | null;
    /** A paid end's only, 0 once past it. */
    days_left: number | null;
    plan: Plan;
  } | null;
  usage: { users_count: number; branches_count: number };
  /** The active plans, by monthly price. */
  plans: Plan[];
  /** The earlier rows, newest first. */
  history: {
    id: number;
    status: SubscriptionStatus;
    billing_cycle: BillingCycle | null;
    starts_at: string;
    ends_on: string | null;
    trial_ends_at: string | null;
    current_period_ends_at: string | null;
    plan: { id: number; name_ar: string };
  }[];
  contact: { email: string | null; phone: string | null; payment_instructions: string | null };
};

export type RenewalValues = { plan_id: number; billing_cycle: BillingCycle; message: string };

/** `GET /api/v1/subscription`. */
export function useSubscription() {
  return useQuery({
    queryKey: ['subscription'],
    queryFn: () => api.get<{ data: SubscriptionPage }>('/api/v1/subscription'),
    select: (answer) => answer.data,
  });
}

/** `POST /api/v1/subscription/renewal-request`: an email to the platform owner; 429 after three a day (SB-05). */
export function useRenewalRequest() {
  return useMutation({
    mutationFn: (values: RenewalValues) => api.post<{ data: { sent: true } }>('/api/v1/subscription/renewal-request', values),
  });
}
