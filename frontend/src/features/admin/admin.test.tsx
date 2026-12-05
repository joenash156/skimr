import { screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { tokenStore } from '@/lib/auth/tokenStore';
import { toastStore } from '@/lib/toast';
import { apiError, mockApi, respond, session } from '@/test/mockAdapter';
import { loadTranslations } from '@/test/render';
import { meFixture, renderApp } from '@/test/renderApp';
import { toDetail } from './api';

vi.mock('@marsidev/react-turnstile', () => import('@/test/turnstileMock'));

beforeAll(async () => {
  await Promise.all([
    loadTranslations(['common', 'admin']),
    import('./AdminLayout'),
    import('./users/AdminUsersPage'),
    import('./users/AdminUserDetailPage'),
    import('./stats/AdminStatsPage'),
    import('./audit/AuditLogPage'),
  ]);
});
beforeEach(() => {
  tokenStore.clear();
  localStorage.clear();
  toastStore.reset();
});
afterEach(() => vi.restoreAllMocks());

const KOFI = {
  id: '8b22a613-dc71-4b85-93b1-42a76b91c5e0',
  first_name: 'Kofi',
  last_name: 'Boateng',
  other_names: null,
  email: 'kofi@example.com',
  role: 'user',
  status: 'active',
  email_verified: true,
  project_count: 2,
  source_count: 9,
  created_at: '2026-11-20T09:30:00+00:00',
  last_login_at: null,
};

const DETAIL = {
  ...KOFI,
  phone: null,
  institution: 'University of Ghana',
  discipline: null,
  usage: {
    ai_calls_today: 12,
    ai_calls_limit: 40,
    ai_calls_this_month: 80,
    storage_bytes: 5_242_880,
    storage_limit_bytes: 209_715_200,
  },
  activity: [
    {
      id: 'created',
      type: 'account_created',
      actor_role: 'user',
      created_at: '2026-11-20T09:30:00+00:00',
      reason: null,
    },
  ],
};

const STATS = {
  days: 30,
  totals: { users: 120, new_users: 14, projects: 40, sources: 300 },
  signups_per_day: [{ day: '2026-12-04', count: 3 }],
  sources_by_type: [{ type: 'pdf', ready: 20, failed: 2 }],
  ai_calls_by_provider: [{ provider: 'gemini', ok: 50, fallback: 4, failed: 1 }],
  jobs: { total: 40, failed: 2, failure_rate: 0.05 },
};

const ENTRY = {
  id: 7,
  action: 'admin.user.suspended',
  actor: { id: 'a1', name: 'Abena Owusu', email: 'abena@example.com', role: 'admin' },
  target_type: 'user',
  target_id: KOFI.id,
  reason: 'Spam uploads',
  meta: null,
  ip: '203.0.113.10',
  created_at: '2026-12-04T10:00:00+00:00',
};

interface Call {
  method: string | undefined;
  url: string | undefined;
  params: Record<string, unknown> | undefined;
  data: unknown;
}

function fakeApi({ role = 'admin', actionError = null as object | null } = {}) {
  const calls: Call[] = [];
  mockApi((config) => {
    const data: unknown = typeof config.data === 'string' ? JSON.parse(config.data) : config.data;
    calls.push({
      method: config.method,
      url: config.url,
      params: config.params as Record<string, unknown> | undefined,
      data,
    });
    if (config.url === '/auth/refresh') return respond(config, 200, session('t'));
    if (config.url === '/me') return respond(config, 200, { data: meFixture({ role }) });
    if (config.url === '/ai/warmup') return respond(config, 200, { data: { ready: true } });
    if (config.url === '/admin/users') {
      return respond(config, 200, { data: [KOFI], meta: { page: 1, per_page: 20, total: 1 } });
    }
    if (config.url === `/admin/users/${KOFI.id}`) return respond(config, 200, { data: DETAIL });
    if (config.url === `/admin/users/${KOFI.id}/suspend`) {
      if (actionError) return respond(config, 409, actionError);
      return respond(config, 200, {
        data: {
          ...DETAIL,
          status: 'suspended',
          activity: [
            {
              id: 'audit-1',
              type: 'suspended',
              actor_role: 'admin',
              created_at: '2026-12-04T10:00:00+00:00',
              reason: 'Spam uploads',
            },
            ...DETAIL.activity,
          ],
        },
      });
    }
    if (config.url === '/admin/stats') return respond(config, 200, { data: STATS });
    if (config.url === '/admin/audit-logs') {
      return respond(config, 200, { data: [ENTRY], meta: { page: 1, per_page: 50, total: 1 } });
    }
    return respond(config, 404, apiError('NOT_FOUND'));
  });
  return calls;
}

describe('Admin users (F12)', () => {
  it('maps the API user to the camelCase detail', () => {
    const detail = toDetail(DETAIL as Parameters<typeof toDetail>[0]);
    expect(detail.firstName).toBe('Kofi');
    expect(detail.usage).toEqual({
      aiCallsThisMonth: 80,
      aiCallsToday: 12,
      aiCallsLimit: 40,
      storageBytes: 5_242_880,
      storageLimitBytes: 209_715_200,
    });
    expect(detail.activity[0]).not.toHaveProperty('reason');
  });

  it('lists users and sends the search, status and sort', async () => {
    const calls = fakeApi();
    const { user } = renderApp('/admin');

    expect(
      await screen.findByRole('link', { name: 'Kofi Boateng' }, { timeout: 10_000 }),
    ).toHaveAttribute('href', `/admin/users/${KOFI.id}`);
    // Admins only see role=user accounts, so there is no role filter.
    expect(screen.queryByLabelText('Role')).not.toBeInTheDocument();

    await user.type(screen.getByLabelText('Search users'), 'kofi');
    await user.click(screen.getByRole('button', { name: 'Search' }));
    await user.selectOptions(screen.getByLabelText('Status'), 'suspended');
    await user.selectOptions(screen.getByLabelText('Sort by sign-up date'), 'asc');

    await waitFor(() =>
      expect(calls.filter((c) => c.url === '/admin/users').at(-1)?.params).toMatchObject({
        q: 'kofi',
        status: 'suspended',
        sort: 'oldest',
        page: 1,
      }),
    );
  });

  it('suspends a user with a required reason', async () => {
    const calls = fakeApi();
    const { user } = renderApp(`/admin/users/${KOFI.id}`);

    expect(await screen.findByText('12 of 40', {}, { timeout: 10_000 })).toBeInTheDocument();
    expect(screen.getByText('University of Ghana')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Suspend account' }));
    const dialog = await screen.findByRole('dialog');
    await user.click(within(dialog).getByRole('button', { name: 'Suspend account' }));
    expect(calls.some((c) => c.url?.endsWith('/suspend'))).toBe(false);

    await user.type(within(dialog).getByLabelText(/Reason/), 'Spam uploads');
    await user.click(within(dialog).getByRole('button', { name: 'Suspend account' }));

    expect(await screen.findByText('Account suspended')).toBeInTheDocument();
    expect(screen.getByText('“Spam uploads”')).toBeInTheDocument();
    expect(calls.find((c) => c.url?.endsWith('/suspend'))?.data).toEqual({
      reason: 'Spam uploads',
    });
    expect(screen.getByRole('button', { name: 'Reactivate account' })).toBeInTheDocument();
  });

  it('shows the API message when the action is no longer allowed', async () => {
    fakeApi({ actionError: apiError('INVALID_STATE', 'This account is already suspended.') });
    const { user } = renderApp(`/admin/users/${KOFI.id}`);

    await user.click(
      await screen.findByRole('button', { name: 'Suspend account' }, { timeout: 10_000 }),
    );
    const dialog = await screen.findByRole('dialog');
    await user.type(within(dialog).getByLabelText(/Reason/), 'Spam uploads');
    await user.click(within(dialog).getByRole('button', { name: 'Suspend account' }));

    await waitFor(() =>
      expect(toastStore.getSnapshot().at(-1)).toMatchObject({
        tone: 'danger',
        title: 'This account is already suspended.',
      }),
    );
    // The dialog closes; the account is unchanged.
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Suspend account' })).toBeInTheDocument();
  });

  it('is a 404 for ordinary users', async () => {
    const calls = fakeApi({ role: 'user' });
    renderApp('/admin/users');

    expect(
      await screen.findByRole('heading', { level: 1 }, { timeout: 10_000 }),
    ).not.toHaveTextContent('Admin console');
    expect(calls.some((c) => c.url === '/admin/users')).toBe(false);
  });
});

describe('Admin stats and audit log (F12)', () => {
  it('shows totals and tables, and changes the period', async () => {
    const calls = fakeApi({ role: 'super_admin' });
    const { user } = renderApp('/admin/stats');

    expect(await screen.findByText('120', {}, { timeout: 10_000 })).toBeInTheDocument();
    expect(screen.getByText('5%')).toBeInTheDocument();
    expect(screen.getByText('2 of 40 jobs failed')).toBeInTheDocument();
    expect(screen.getByRole('rowheader', { name: 'gemini' })).toBeInTheDocument();
    expect(screen.getByRole('rowheader', { name: 'PDF' })).toBeInTheDocument();

    await user.selectOptions(screen.getByLabelText('Period'), '7');
    await waitFor(() =>
      expect(calls.filter((c) => c.url === '/admin/stats').at(-1)?.params).toEqual({ days: 7 }),
    );
  });

  it('lists audit entries and filters them', async () => {
    const calls = fakeApi();
    const { user } = renderApp('/admin/audit-log');

    expect(await screen.findByText('Spam uploads', {}, { timeout: 10_000 })).toBeInTheDocument();
    expect(screen.getByText('admin.user.suspended')).toBeInTheDocument();
    expect(screen.getByText('The actions you took, newest first.')).toBeInTheDocument();

    await user.type(screen.getByLabelText('Action starts with'), 'admin.user');
    await user.click(screen.getByRole('button', { name: 'Apply filters' }));
    await waitFor(() =>
      expect(calls.filter((c) => c.url === '/admin/audit-logs').at(-1)?.params).toEqual({
        action: 'admin.user',
        page: 1,
        per_page: 50,
      }),
    );
  });
});
