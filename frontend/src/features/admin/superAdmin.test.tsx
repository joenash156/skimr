import { screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { tokenStore } from '@/lib/auth/tokenStore';
import { toastStore } from '@/lib/toast';
import { apiError, mockApi, respond, session } from '@/test/mockAdapter';
import { loadTranslations } from '@/test/render';
import { meFixture, renderApp } from '@/test/renderApp';

vi.mock('@marsidev/react-turnstile', () => import('@/test/turnstileMock'));

beforeAll(async () => {
  await Promise.all([
    loadTranslations(['common', 'admin']),
    import('./AdminLayout'),
    import('./admins/AdminsPage'),
    import('./settings/AdminSettingsPage'),
  ]);
});
beforeEach(() => {
  tokenStore.clear();
  localStorage.clear();
  toastStore.reset();
});
afterEach(() => vi.restoreAllMocks());

const ME_ID = '3f2c9a1e-7b5d-4e8a-9c1f-2a6b8d0e4f17';

const ABENA = {
  id: '5d1c0b2a-1111-4c3b-8d2e-9f0a1b2c3d4e',
  first_name: 'Abena',
  last_name: 'Owusu',
  other_names: null,
  email: 'abena@example.com',
  role: 'admin',
  status: 'active',
  email_verified: true,
  project_count: 0,
  source_count: 0,
  created_at: '2026-11-25T09:00:00+00:00',
  last_login_at: null,
  invite_expires_at: null,
};

const SELF = {
  ...ABENA,
  id: ME_ID,
  first_name: 'Ama',
  last_name: 'Mensah',
  email: 'ama@example.com',
  role: 'super_admin',
};

const SETTINGS = {
  maintenance: { enabled: false, message: null },
  features: { upload_images: true, add_link: true, paste_text: true, discover: true, chat: false },
  quotas: {
    ai_requests_per_day: 40,
    links_per_day: 30,
    ocr_pages_per_day: 10,
    sources_per_project: 30,
    sources_per_user: 100,
    storage_mb: 200,
  },
  updated_at: null,
};

interface Call {
  method: string | undefined;
  url: string | undefined;
  data: unknown;
}

function fakeApi({ role = 'super_admin', inviteError = null as object | null } = {}) {
  const calls: Call[] = [];
  let admins: object[] = [ABENA, SELF];
  mockApi((config) => {
    const data: unknown = typeof config.data === 'string' ? JSON.parse(config.data) : config.data;
    calls.push({ method: config.method, url: config.url, data });
    if (config.url === '/auth/refresh') return respond(config, 200, session('t'));
    if (config.url === '/me') return respond(config, 200, { data: meFixture({ role }) });
    if (config.url === '/ai/warmup') return respond(config, 200, { data: { ready: true } });
    if (config.url === '/admin/admins' && config.method === 'get') {
      return respond(config, 200, { data: admins });
    }
    if (config.url === '/admin/admins' && config.method === 'post') {
      if (inviteError) return respond(config, 409, inviteError);
      const body = data as { first_name: string; last_name: string; email: string };
      const invited = {
        ...ABENA,
        ...body,
        id: 'new-admin',
        status: 'invited',
        invite_expires_at: '2099-01-01T00:00:00+00:00',
      };
      admins = [invited, ...admins];
      return respond(config, 201, { data: invited });
    }
    if (config.url === `/admin/admins/${ABENA.id}/demote`) {
      admins = admins.map((a) => (a === ABENA ? { ...ABENA, role: 'user' } : a));
      return respond(config, 200, { data: { ...ABENA, role: 'user' } });
    }
    if (config.url === '/admin/settings' && config.method === 'get') {
      return respond(config, 200, { data: SETTINGS });
    }
    if (config.url === '/admin/settings' && config.method === 'patch') {
      return respond(config, 200, {
        data: {
          ...SETTINGS,
          maintenance: { enabled: true, message: 'Back soon.' },
          quotas: { ...SETTINGS.quotas, ai_requests_per_day: 60 },
          updated_at: '2026-12-05T10:00:00+00:00',
        },
      });
    }
    return respond(config, 404, apiError('NOT_FOUND'));
  });
  return calls;
}

describe('Super admin: admins (F12)', () => {
  it('shows the Admins and Settings tabs to super admins only', async () => {
    fakeApi({ role: 'admin' });
    renderApp('/admin/admins');

    // An admin reaching the super-admin page gets the 404 page.
    expect(
      await screen.findByRole('heading', { name: 'Page not found' }, { timeout: 10_000 }),
    ).toBeInTheDocument();
    const sections = screen.getByRole('navigation', { name: 'Admin sections' });
    expect(within(sections).queryByRole('link', { name: 'Admins' })).not.toBeInTheDocument();
    expect(within(sections).queryByRole('link', { name: 'Settings' })).not.toBeInTheDocument();
  });

  it('invites an admin', async () => {
    const calls = fakeApi();
    const { user } = renderApp('/admin/admins');

    await screen.findByText('abena@example.com', {}, { timeout: 10_000 });
    // No actions on your own account.
    expect(
      screen.queryByRole('button', { name: 'Suspend ama@example.com' }),
    ).not.toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: 'Invite admin' }));
    const dialog = await screen.findByRole('dialog');
    await user.click(within(dialog).getByRole('button', { name: 'Send invitation' }));
    expect(calls.some((c) => c.method === 'post' && c.url === '/admin/admins')).toBe(false);

    await user.type(within(dialog).getByLabelText(/First name/), 'Kojo');
    await user.type(within(dialog).getByLabelText(/Last name/), 'Asante');
    await user.type(within(dialog).getByLabelText(/Email address/), 'kojo@example.com');
    await user.click(within(dialog).getByRole('button', { name: 'Send invitation' }));

    expect(await screen.findByText('kojo@example.com')).toBeInTheDocument();
    expect(screen.getByText(/Invitation link valid until/)).toBeInTheDocument();
    expect(calls.find((c) => c.method === 'post' && c.url === '/admin/admins')?.data).toEqual({
      first_name: 'Kojo',
      last_name: 'Asante',
      email: 'kojo@example.com',
    });
  });

  it('shows a taken email next to the field', async () => {
    fakeApi({
      inviteError: apiError('CONFLICT', 'An account with this email already exists.'),
    });
    const { user } = renderApp('/admin/admins');

    await user.click(
      await screen.findByRole('button', { name: 'Invite admin' }, { timeout: 10_000 }),
    );
    const dialog = await screen.findByRole('dialog');
    await user.type(within(dialog).getByLabelText(/First name/), 'Kojo');
    await user.type(within(dialog).getByLabelText(/Last name/), 'Asante');
    await user.type(within(dialog).getByLabelText(/Email address/), 'abena@example.com');
    await user.click(within(dialog).getByRole('button', { name: 'Send invitation' }));

    expect(
      await within(dialog).findByText('An account with this email already exists.'),
    ).toBeInTheDocument();
  });

  it('demotes an admin with a reason', async () => {
    const calls = fakeApi();
    const { user } = renderApp('/admin/admins');

    await user.click(
      await screen.findByRole(
        'button',
        { name: 'Demote abena@example.com to user' },
        { timeout: 10_000 },
      ),
    );
    const dialog = await screen.findByRole('dialog');
    await user.type(within(dialog).getByLabelText(/Reason/), 'Left the team');
    await user.click(within(dialog).getByRole('button', { name: 'Demote to user' }));

    await waitFor(() =>
      expect(calls.find((c) => c.url === `/admin/admins/${ABENA.id}/demote`)?.data).toEqual({
        reason: 'Left the team',
      }),
    );
    await waitFor(() =>
      expect(toastStore.getSnapshot().at(-1)?.title).toBe('Admin demoted to user.'),
    );
  });
});

describe('Super admin: settings (F12)', () => {
  it('sends only what changed', async () => {
    const calls = fakeApi();
    const { user } = renderApp('/admin/settings');

    const maintenance = await screen.findByRole(
      'switch',
      { name: /Maintenance mode/ },
      { timeout: 10_000 },
    );
    await user.click(maintenance);
    expect(screen.getByText(/turns away every signed-in user/)).toBeInTheDocument();
    await user.type(screen.getByLabelText(/Message for users/), 'Back soon.');
    const ai = screen.getByLabelText('AI requests per day');
    await user.clear(ai);
    await user.type(ai, '60');
    await user.click(screen.getByRole('button', { name: 'Save settings' }));

    await waitFor(() =>
      expect(calls.find((c) => c.method === 'patch')?.data).toEqual({
        maintenance: { enabled: true, message: 'Back soon.' },
        quotas: { ai_requests_per_day: 60 },
      }),
    );
    expect(await screen.findByText(/Last changed/)).toBeInTheDocument();
  });

  it('checks quota ranges before saving', async () => {
    const calls = fakeApi();
    const { user } = renderApp('/admin/settings');

    const storage = await screen.findByLabelText('Storage per user (MB)', {}, { timeout: 10_000 });
    await user.clear(storage);
    await user.type(storage, '0');
    await user.click(screen.getByRole('button', { name: 'Save settings' }));

    expect(await screen.findByText('Enter a whole number from 1 to 100000.')).toBeInTheDocument();
    expect(calls.some((c) => c.method === 'patch')).toBe(false);
  });
});
