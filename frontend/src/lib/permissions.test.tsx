import { QueryClientProvider } from '@tanstack/react-query';
import { renderHook, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { describe, expect, it } from 'vitest';
import { createQueryClient } from '@/app/providers';
import { meHandler } from '@/test/mocks/handlers';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';
import { can, useCan } from './permissions';

// S1-06 part 5, field for field.
const fields = {
  data: ['user', 'abilities', 'company', 'subscription', 'read_only', 'require_two_factor', 'company_header'],
  user: ['id', 'name', 'email', 'phone', 'branch_id', 'branch', 'is_owner', 'is_platform_owner', 'email_verified_at', 'two_factor_enabled', 'two_factor_enabled_at', 'role'],
  role: ['key', 'name_ar'],
  company: ['id', 'name', 'base_currency_code', 'timezone', 'status'],
  subscription: ['status', 'trial_ends_at', 'current_period_ends_at', 'ends_on', 'suspended_on', 'trial_days_left'],
  company_header: ['name', 'legal_name', 'tax_number', 'address', 'phone', 'email', 'has_logo'],
};
const keys = (o: object) => Object.keys(o).sort();

describe('the GET /api/v1/me mocks', () => {
  it('has one answer per role and one for a read-only company', () => {
    expect(Object.keys(meAnswers).sort()).toEqual(
      ['accountant', 'data_entry', 'owner', 'platform_owner', 'read_only', 'viewer'].sort(),
    );
  });

  it.each(Object.entries(meAnswers))('%s matches S1-06 part 5 field for field', (_, { data }) => {
    expect(keys(data)).toEqual([...fields.data].sort());
    expect(keys(data.user)).toEqual([...fields.user].sort());
    if (data.user.role) expect(keys(data.user.role)).toEqual([...fields.role].sort());
    if (data.company) expect(keys(data.company)).toEqual([...fields.company].sort());
    if (data.subscription) expect(keys(data.subscription)).toEqual([...fields.subscription].sort());
    if (data.company_header) expect(keys(data.company_header)).toEqual([...fields.company_header].sort());
  });

  it('the platform owner has no company, no subscription and no ability', () => {
    const { data } = meAnswers.platform_owner;
    expect(data.user.is_platform_owner).toBe(true);
    expect(data.company).toBeNull();
    expect(data.subscription).toBeNull();
    expect(data.abilities).toEqual([]);
  });

  it('the read-only company has an expired subscription', () => {
    const { data } = meAnswers.read_only;
    expect(data.read_only).toBe(true);
    expect(data.subscription?.status).toBe('expired');
  });
});

describe('can', () => {
  it('follows the abilities of each role (C5)', () => {
    const { owner, accountant, data_entry, viewer, platform_owner } = meAnswers;
    expect(can(owner.data, 'subscription.manage')).toBe(true);
    expect(can(accountant.data, 'subscription.manage')).toBe(false);
    expect(can(accountant.data, 'periods.lock')).toBe(true);
    expect(can(data_entry.data, 'vouchers.post')).toBe(true);
    expect(can(data_entry.data, 'vouchers.reverse')).toBe(false);
    expect(can(data_entry.data, 'journal.view')).toBe(false);
    expect(can(viewer.data, 'reports.view')).toBe(true);
    expect(can(viewer.data, 'invoices.create')).toBe(false);
    expect(can(platform_owner.data, 'reports.view')).toBe(false);
    expect(can(undefined, 'reports.view')).toBe(false);
  });

  it('useCan reads the abilities of GET /api/v1/me', async () => {
    server.use(meHandler('viewer'));
    const client = createQueryClient();
    const wrapper = ({ children }: { children: ReactNode }) => (
      <QueryClientProvider client={client}>{children}</QueryClientProvider>
    );
    const { result } = renderHook(() => useCan(), { wrapper });

    expect(result.current('reports.view')).toBe(false);
    await waitFor(() => expect(result.current('reports.view')).toBe(true));
    expect(result.current('journal.create')).toBe(false);
  });
});
