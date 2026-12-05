import { screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { tokenStore } from '@/lib/auth/tokenStore';
import { apiError, mockApi, respond, session } from '@/test/mockAdapter';
import { loadTranslations } from '@/test/render';
import { meFixture, renderApp } from '@/test/renderApp';
import type { Notification } from './api';
import { target } from './NotificationsPage';

vi.mock('@marsidev/react-turnstile', () => import('@/test/turnstileMock'));

beforeAll(async () => {
  await Promise.all([
    loadTranslations(['common', 'projects', 'notifications', 'sharing']),
    import('./NotificationsPage'),
    import('@/features/sharing/AcceptInvitationPage'),
  ]);
});
beforeEach(() => {
  tokenStore.clear();
  localStorage.clear();
});
afterEach(() => vi.restoreAllMocks());

const SOURCES: Notification = {
  id: 'n1',
  type: 'sources_ready',
  data: {
    project_id: 'p1',
    project_title: 'AI adoption in Ghanaian SMEs',
    ready: 4,
    failed: 1,
    sources: [],
  },
  read: false,
  created_at: '2026-12-05T09:00:00+00:00',
};

const INVITE: Notification = {
  id: 'n2',
  type: 'project_invite',
  data: {
    project_id: null,
    project_title: 'Water policy',
    inviter_name: 'Kofi Boateng',
    role: 'viewer',
    link: 'https://skimr.test/app/invitations/accept?token=abc',
  },
  read: false,
  created_at: '2026-12-05T08:00:00+00:00',
};

const JOINED: Notification = {
  id: 'n3',
  type: 'member_joined',
  data: {
    project_id: 'p1',
    project_title: 'AI adoption in Ghanaian SMEs',
    member_name: 'Efua Asante',
    role: 'editor',
  },
  read: true,
  created_at: '2026-12-01T08:00:00+00:00',
};

interface Call {
  method: string | undefined;
  url: string | undefined;
  params: unknown;
  data: unknown;
}

function fakeApi(start: Notification[] = [SOURCES, INVITE, JOINED]) {
  const calls: Call[] = [];
  let items = start.map((item) => ({ ...item }));
  mockApi((config) => {
    const data: unknown = typeof config.data === 'string' ? JSON.parse(config.data) : config.data;
    calls.push({ method: config.method, url: config.url, params: config.params, data });
    if (config.url === '/auth/refresh') return respond(config, 200, session('t'));
    if (config.url === '/me') return respond(config, 200, { data: meFixture() });
    if (config.url === '/ai/warmup') return respond(config, 200, { data: { ready: true } });
    if (config.url === '/notifications' && config.method === 'get') {
      const params = (config.params ?? {}) as { unread?: number; per_page?: number };
      const visible = params.unread ? items.filter((item) => !item.read) : items;
      return respond(config, 200, {
        data: visible.slice(0, params.per_page ?? 20),
        meta: {
          page: 1,
          per_page: params.per_page ?? 20,
          total: visible.length,
          unread: items.filter((item) => !item.read).length,
        },
      });
    }
    if (config.url === '/notifications' && config.method === 'patch') {
      const ids = (data as { ids?: string[] }).ids;
      items = items.map((item) => (!ids || ids.includes(item.id) ? { ...item, read: true } : item));
      return respond(config, 200, { data: { unread: items.filter((item) => !item.read).length } });
    }
    return respond(config, 404, apiError('NOT_FOUND'));
  });
  return calls;
}

describe('Notifications (R5)', () => {
  it('lists notifications written from their type, and the bell counts the unread ones', async () => {
    fakeApi();
    renderApp('/notifications');

    expect(
      await screen.findByText(
        'Sources processed in “AI adoption in Ghanaian SMEs”',
        {},
        { timeout: 10_000 },
      ),
    ).toBeInTheDocument();
    expect(screen.getByText('4 ready, 1 could not be read.')).toBeInTheDocument();
    expect(screen.getByText('Kofi Boateng invited you to “Water policy”')).toBeInTheDocument();
    expect(screen.getByText('As a viewer. Open to accept.')).toBeInTheDocument();
    expect(
      screen.getByText('Efua Asante joined “AI adoption in Ghanaian SMEs”'),
    ).toBeInTheDocument();
    expect(screen.getAllByText('Unread')).toHaveLength(2);
    expect(
      await screen.findByRole('link', { name: 'Notifications, 2 unread' }),
    ).toBeInTheDocument();
  });

  it('marks everything as read', async () => {
    const calls = fakeApi();
    const { user } = renderApp('/notifications');

    await user.click(
      await screen.findByRole('button', { name: 'Mark all as read' }, { timeout: 10_000 }),
    );
    await waitFor(() => expect(screen.queryAllByText('Unread')).toHaveLength(0));
    expect(calls.find((c) => c.method === 'patch')?.data).toEqual({});
    await waitFor(() =>
      expect(screen.queryByRole('link', { name: /unread/ })).not.toBeInTheDocument(),
    );
    expect(screen.getByRole('button', { name: 'Mark all as read' })).toBeDisabled();
  });

  it('opening an invitation marks it read and goes to the accept page', async () => {
    const calls = fakeApi();
    const { user } = renderApp('/notifications');

    await user.click(
      await screen.findByText(
        'Kofi Boateng invited you to “Water policy”',
        {},
        { timeout: 10_000 },
      ),
    );
    expect(
      await screen.findByRole('button', { name: 'Accept invitation' }, { timeout: 10_000 }),
    ).toBeInTheDocument();
    expect(calls.find((c) => c.method === 'patch')?.data).toEqual({ ids: ['n2'] });
  });

  it('filters to unread and explains when there are none', async () => {
    const calls = fakeApi([JOINED]);
    const { user } = renderApp('/notifications');

    const group = await screen.findByRole('group', { name: 'Show' }, { timeout: 10_000 });
    await user.click(within(group).getByRole('button', { name: 'Unread (0)' }));
    expect(await screen.findByText('All caught up')).toBeInTheDocument();
    expect(
      calls.some(
        (c) => c.url === '/notifications' && (c.params as { unread?: number }).unread === 1,
      ),
    ).toBe(true);
  });

  it('explains an empty list', async () => {
    fakeApi([]);
    renderApp('/notifications');
    expect(
      await screen.findByText('No notifications yet', {}, { timeout: 10_000 }),
    ).toBeInTheDocument();
  });
});

describe('notification targets', () => {
  it('leads each type to the right screen', () => {
    expect(target(SOURCES)).toBe('/projects/p1/sources');
    expect(target(JOINED)).toBe('/projects/p1/sharing');
    expect(target({ ...SOURCES, type: 'synthesis_ready' })).toBe('/projects/p1/synthesis');
    expect(target(INVITE)).toBe('/invitations/accept?token=abc');
    expect(target({ ...INVITE, data: { ...INVITE.data, link: 'not a url' } })).toBe('/shared');
  });
});
