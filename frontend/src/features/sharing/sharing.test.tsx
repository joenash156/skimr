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

const VERSION = (id: string, version: number, isPublic: boolean) => ({
  id,
  version,
  language: 'en',
  created_at: `2026-12-0${version}T09:00:00+00:00`,
  dropped_count: 0,
  is_public: isPublic,
});

const PUBLIC_URL = 'https://skimr.test/en/s/ai-adoption-in-ghanaian-smes-1a2b3c4d';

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
  versions = 0,
  publishedId = null as string | null,
} = {}) {
  const calls: Call[] = [];
  let live = publishedId;
  const list = () =>
    Array.from({ length: versions }, (_, index) => {
      const version = versions - index;
      return VERSION(`s${version}`, version, live === `s${version}`);
    });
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
    if (config.url === '/projects/p1/syntheses') {
      return respond(config, 200, { data: { versions: list(), job: null } });
    }
    const publish = /^\/projects\/p1\/syntheses\/(s\d)\/publish$/.exec(config.url ?? '');
    if (publish) {
      live = config.method === 'post' ? (publish[1] ?? null) : null;
    }
    const one = /^\/projects\/p1\/syntheses\/(s\d)(?:\/publish)?$/.exec(config.url ?? '');
    if (one) {
      const found = list().find((version) => version.id === one[1]);
      if (!found) return respond(config, 404, apiError('NOT_FOUND'));
      return respond(config, 200, {
        data: { ...found, public_url: found.is_public ? PUBLIC_URL : null, items: [] },
      });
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

describe('Publishing the synthesis (F19)', () => {
  it('publishes the latest version after the warning and shows the link', async () => {
    const calls = fakeApi({ versions: 2 });
    const { user } = renderApp('/projects/p1/sharing');

    await user.click(
      await screen.findByRole('switch', { name: 'Publish the synthesis' }, { timeout: 10_000 }),
    );
    const dialog = await screen.findByRole('dialog', { name: 'Publish version 2?' });
    expect(within(dialog).getByText(/search engines can list it/)).toBeInTheDocument();
    expect(within(dialog).getByText(/full text of your sources stay private/)).toBeInTheDocument();
    await user.click(within(dialog).getByRole('button', { name: 'Publish' }));

    expect(await screen.findByLabelText('Public link')).toHaveValue(PUBLIC_URL);
    expect(screen.getByText('Version 2 is public.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: /Open the public page/ })).toHaveAttribute(
      'href',
      PUBLIC_URL,
    );
    expect(
      calls.some((c) => c.method === 'post' && c.url === '/projects/p1/syntheses/s2/publish'),
    ).toBe(true);
  });

  it('unpublishes after confirming', async () => {
    const calls = fakeApi({ versions: 1, publishedId: 's1' });
    const { user } = renderApp('/projects/p1/sharing');

    expect(await screen.findByLabelText('Public link', {}, { timeout: 10_000 })).toHaveValue(
      PUBLIC_URL,
    );
    await user.click(screen.getByRole('switch', { name: 'Publish the synthesis' }));
    const dialog = await screen.findByRole('dialog', { name: 'Take the page down?' });
    await user.click(within(dialog).getByRole('button', { name: 'Unpublish' }));

    expect(
      await screen.findByText('Only you and the people you invite can see it.'),
    ).toBeInTheDocument();
    expect(screen.queryByLabelText('Public link')).not.toBeInTheDocument();
    expect(
      calls.some((c) => c.method === 'delete' && c.url === '/projects/p1/syntheses/s1/publish'),
    ).toBe(true);
  });

  it('moves the public page to another version', async () => {
    const calls = fakeApi({ versions: 2, publishedId: 's1' });
    const { user } = renderApp('/projects/p1/sharing');

    await screen.findByText('Version 1 is public.', {}, { timeout: 10_000 });
    await user.selectOptions(screen.getByLabelText('Version'), 's2');
    await user.click(screen.getByRole('button', { name: 'Publish version 2 instead' }));

    expect(await screen.findByText('Version 2 is public.')).toBeInTheDocument();
    expect(
      calls.some((c) => c.method === 'post' && c.url === '/projects/p1/syntheses/s2/publish'),
    ).toBe(true);
  });

  it('asks for a synthesis first', async () => {
    fakeApi();
    renderApp('/projects/p1/sharing');

    expect(
      await screen.findByText(/Generate a synthesis first/, {}, { timeout: 10_000 }),
    ).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Open the Synthesis tab' })).toHaveAttribute(
      'href',
      '/projects/p1/synthesis',
    );
    expect(screen.queryByRole('switch')).not.toBeInTheDocument();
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
