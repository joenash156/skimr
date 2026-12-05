import { screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { tokenStore } from '@/lib/auth/tokenStore';
import { apiError, mockApi, respond, session } from '@/test/mockAdapter';
import { loadTranslations } from '@/test/render';
import { meFixture, renderApp } from '@/test/renderApp';

vi.mock('@marsidev/react-turnstile', () => import('@/test/turnstileMock'));

beforeAll(async () => {
  await Promise.all([
    loadTranslations(['common', 'projects', 'sharing']),
    import('@/features/projects/workspace/ProjectWorkspace'),
    import('./SharingTab'),
    import('./SharedPage'),
    import('./AcceptInvitationPage'),
  ]);
});
beforeEach(() => {
  tokenStore.clear();
  localStorage.clear();
});
afterEach(() => vi.restoreAllMocks());

const PROJECT = {
  id: 'p1',
  title: 'AI adoption in Ghanaian SMEs',
  research_question: null,
  disciplines: [],
  language: 'en',
  status: 'active',
  role: 'owner',
  source_count: 2,
  ready_count: 2,
  processing_count: 0,
  created_at: '2026-12-01T09:00:00+00:00',
  updated_at: '2026-12-03T09:00:00+00:00',
};

const ACCEPTED = {
  id: 'm1',
  email: 'efua@example.com',
  name: 'Efua Asante',
  role: 'editor',
  status: 'accepted',
  invited_at: '2026-12-02T09:00:00+00:00',
  expires_at: null,
};

const EXPIRED = {
  id: 'm2',
  email: 'kojo@example.com',
  name: null,
  role: 'viewer',
  status: 'expired',
  invited_at: '2026-11-20T09:00:00+00:00',
  expires_at: '2026-11-27T09:00:00+00:00',
};

interface Call {
  method: string | undefined;
  url: string | undefined;
  data: unknown;
}

function fakeApi({
  role = 'owner',
  members = [ACCEPTED, EXPIRED] as object[],
  inviteError = null as ReturnType<typeof apiError> | null,
  inviteStatus = 409,
  shared = [] as object[],
  acceptError = null as ReturnType<typeof apiError> | null,
} = {}) {
  const calls: Call[] = [];
  mockApi((config) => {
    const data: unknown = typeof config.data === 'string' ? JSON.parse(config.data) : config.data;
    calls.push({ method: config.method, url: config.url, data });
    if (config.url === '/auth/refresh') return respond(config, 200, session('t'));
    if (config.url === '/me') return respond(config, 200, { data: meFixture() });
    if (config.url === '/ai/warmup') return respond(config, 200, { data: { ready: true } });
    if (config.url === '/projects/p1') return respond(config, 200, { data: { ...PROJECT, role } });
    if (config.url === '/projects/p1/members' && config.method === 'get') {
      return respond(config, 200, {
        data: { owner: { name: 'Ama Mensah', email: 'ama@example.com' }, members },
      });
    }
    if (config.url === '/projects/p1/members' && config.method === 'post') {
      if (inviteError) return respond(config, inviteStatus, inviteError);
      const body = data as { email: string; role: string };
      return respond(config, 201, {
        data: {
          member: { ...EXPIRED, id: 'm3', email: body.email, role: body.role, status: 'invited' },
          invite_link: 'https://skimr.test/app/invitations/accept?token=abc',
        },
      });
    }
    if (config.url?.startsWith('/projects/p1/members/') && config.method === 'delete') {
      return respond(config, 204);
    }
    if (config.url === '/projects') {
      return respond(config, 200, {
        data: shared,
        meta: { page: 1, per_page: 12, total: shared.length },
      });
    }
    if (config.url === '/invites/accept') {
      if (acceptError) return respond(config, 403, acceptError);
      return respond(config, 200, { data: { ...PROJECT, role: 'editor' } });
    }
    return respond(config, 404, apiError('NOT_FOUND'));
  });
  return calls;
}

describe('Sharing tab (F18)', () => {
  it('lists the owner, members and an expired invitation', async () => {
    fakeApi();
    renderApp('/projects/p1/sharing');

    expect(await screen.findByText('Efua Asante', {}, { timeout: 10_000 })).toBeInTheDocument();
    expect(screen.getByText('Ama Mensah')).toBeInTheDocument();
    expect(screen.getByText('kojo@example.com')).toBeInTheDocument();
    expect(screen.getByText('Invitation expired')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Remove' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Cancel invitation' })).toBeInTheDocument();
  });

  it('invites by email and shows the link to copy', async () => {
    const calls = fakeApi({ members: [] });
    const { user } = renderApp('/projects/p1/sharing');

    await screen.findByText('No one else has access yet.', {}, { timeout: 10_000 });
    await user.type(screen.getByLabelText(/Email address/), 'kofi@example.com');
    await user.selectOptions(screen.getByLabelText('Role'), 'viewer');
    await user.click(screen.getByRole('button', { name: 'Send invitation' }));

    expect(await screen.findByText('Invitation sent to kofi@example.com')).toBeInTheDocument();
    expect(screen.getByLabelText('Invitation link')).toHaveValue(
      'https://skimr.test/app/invitations/accept?token=abc',
    );
    expect(
      calls.find((c) => c.method === 'post' && c.url === '/projects/p1/members')?.data,
    ).toEqual({
      email: 'kofi@example.com',
      role: 'viewer',
    });
  });

  it('shows a field error from the API next to the email', async () => {
    fakeApi({
      members: [],
      inviteStatus: 422,
      inviteError: apiError('VALIDATION_FAILED', 'Check the form.', {
        fields: { email: "You own this project, so you can't invite yourself." },
      }),
    });
    const { user } = renderApp('/projects/p1/sharing');

    await screen.findByText('No one else has access yet.', {}, { timeout: 10_000 });
    await user.type(screen.getByLabelText(/Email address/), 'ama@example.com');
    await user.click(screen.getByRole('button', { name: 'Send invitation' }));
    expect(
      await screen.findByText("You own this project, so you can't invite yourself."),
    ).toBeInTheDocument();
  });

  it('removes a member after confirming', async () => {
    const calls = fakeApi();
    const { user } = renderApp('/projects/p1/sharing');

    await user.click(await screen.findByRole('button', { name: 'Remove' }, { timeout: 10_000 }));
    const dialog = await screen.findByRole('dialog');
    await user.click(within(dialog).getByRole('button', { name: 'Remove access' }));

    expect(await screen.findByText('efua@example.com no longer has access.')).toBeInTheDocument();
    expect(calls.some((c) => c.method === 'delete' && c.url === '/projects/p1/members/m1')).toBe(
      true,
    );
  });

  it('tells editors and viewers that only the owner manages sharing', async () => {
    const calls = fakeApi({ role: 'viewer' });
    renderApp('/projects/p1/sharing');

    expect(
      await screen.findByText('Only the owner manages sharing', {}, { timeout: 10_000 }),
    ).toBeInTheDocument();
    expect(calls.some((c) => c.url === '/projects/p1/members')).toBe(false);
  });
});

describe('Shared with me (F18)', () => {
  it('lists projects shared with me', async () => {
    const calls = fakeApi({ shared: [{ ...PROJECT, role: 'viewer' }] });
    renderApp('/shared');

    expect(
      await screen.findByText('AI adoption in Ghanaian SMEs', {}, { timeout: 10_000 }),
    ).toBeInTheDocument();
    expect(screen.getByText('Viewer')).toBeInTheDocument();
    await waitFor(() => expect(calls.some((c) => c.url === '/projects')).toBe(true));
  });

  it('explains the empty state', async () => {
    fakeApi();
    renderApp('/shared');
    expect(
      await screen.findByText('Nothing shared with you yet', {}, { timeout: 10_000 }),
    ).toBeInTheDocument();
  });
});

describe('Accepting an invitation (F18)', () => {
  it('accepts and opens the project', async () => {
    const calls = fakeApi();
    const { user } = renderApp('/invitations/accept?token=abc');

    await user.click(
      await screen.findByRole('button', { name: 'Accept invitation' }, { timeout: 10_000 }),
    );
    expect(
      await screen.findByRole('heading', { name: 'AI adoption in Ghanaian SMEs' }),
    ).toBeInTheDocument();
    expect(calls.find((c) => c.url === '/invites/accept')?.data).toEqual({ token: 'abc' });
  });

  it('offers to switch account when the invitation is for another address', async () => {
    fakeApi({
      acceptError: apiError(
        'FORBIDDEN',
        'This invitation was sent to kofi@example.com. Sign in with that address to accept it.',
      ),
    });
    const { user } = renderApp('/invitations/accept?token=abc');

    await user.click(
      await screen.findByRole('button', { name: 'Accept invitation' }, { timeout: 10_000 }),
    );
    expect(
      await screen.findByText(
        'This invitation was sent to kofi@example.com. Sign in with that address to accept it.',
      ),
    ).toBeInTheDocument();
    expect(
      screen.getByRole('button', { name: 'Sign in with another account' }),
    ).toBeInTheDocument();
  });

  it('explains a link without a token', async () => {
    fakeApi();
    renderApp('/invitations/accept');
    expect(
      await screen.findByText(
        'This link is incomplete. Open it again from the invitation email.',
        {},
        { timeout: 10_000 },
      ),
    ).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Accept invitation' })).toBeDisabled();
  });
});
