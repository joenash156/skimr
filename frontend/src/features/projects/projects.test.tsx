import { screen, waitFor, within } from '@testing-library/react';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { tokenStore } from '@/lib/auth/tokenStore';
import { apiError, mockApi, respond, session } from '@/test/mockAdapter';
import { loadTranslations } from '@/test/render';
import { meFixture, renderApp } from '@/test/renderApp';

vi.mock('@marsidev/react-turnstile', () => import('@/test/turnstileMock'));

// Load the lazy route modules up front: a cold import under a full parallel run
// can take longer than a findBy* wait, which made the first test in a file flaky.
beforeAll(async () => {
  await Promise.all([
    loadTranslations(['common', 'projects', 'sources', 'overview']),
    import('./ProjectsPage'),
    import('./workspace/ProjectWorkspace'),
    import('@/features/sources/SourcesTab'),
  ]);
});
beforeEach(() => {
  tokenStore.clear();
  localStorage.clear();
});

function project(overrides: Record<string, unknown> = {}) {
  return {
    id: 'p1',
    title: 'AI adoption in Ghanaian SMEs',
    research_question: 'What stops small firms adopting AI?',
    disciplines: ['Business'],
    language: 'en',
    status: 'active',
    role: 'owner',
    source_count: 3,
    ready_count: 2,
    processing_count: 1,
    created_at: '2026-12-01T09:00:00+00:00',
    updated_at: '2026-12-03T09:00:00+00:00',
    ...overrides,
  };
}

interface Call {
  method: string | undefined;
  url: string | undefined;
  params: Record<string, unknown> | undefined;
  body: unknown;
}

function fakeApi(projects: ReturnType<typeof project>[]) {
  const calls: Call[] = [];
  mockApi((config) => {
    const body = typeof config.data === 'string' ? JSON.parse(config.data) : null;
    calls.push({ method: config.method, url: config.url, params: config.params, body });
    if (config.url === '/auth/refresh') return respond(config, 200, session('t'));
    if (config.url === '/me') return respond(config, 200, { data: meFixture() });
    if (config.url === '/projects' && config.method === 'get') {
      const q = (config.params as { q?: string } | undefined)?.q;
      const items = q ? projects.filter((item) => item.title.includes(q)) : projects;
      return respond(config, 200, {
        data: items,
        meta: { page: 1, per_page: 12, total: items.length },
      });
    }
    if (config.url === '/projects' && config.method === 'post') {
      return respond(config, 201, {
        data: project({ id: 'p9', ...body, source_count: 0, processing_count: 0 }),
      });
    }
    if (config.url === '/projects/p9')
      return respond(config, 200, {
        data: project({ id: 'p9', title: 'Remote work', source_count: 0 }),
      });
    if (config.url === '/projects/p9/sources') return respond(config, 200, { data: [] });
    if (config.url === '/projects/p1' && config.method === 'delete') return respond(config, 204);
    if (config.url === '/ai/warmup') return respond(config, 200, { data: { ready: true } });
    return respond(config, 404, apiError('NOT_FOUND'));
  });
  return calls;
}

describe('projects list (spec 5.3, F05)', () => {
  it('shows each project as a card with its source counts and role', async () => {
    fakeApi([
      project(),
      project({
        id: 'p2',
        title: 'Remote work and wellbeing',
        role: 'viewer',
        processing_count: 0,
      }),
    ]);
    renderApp('/projects');

    const card = (
      await screen.findByRole('link', { name: 'AI adoption in Ghanaian SMEs' })
    ).closest('article');
    expect(card).not.toBeNull();
    expect(within(card as HTMLElement).getByText('3 sources')).toBeInTheDocument();
    expect(within(card as HTMLElement).getByText('1 processing')).toBeInTheDocument();
    const shared = screen
      .getByRole('link', { name: 'Remote work and wellbeing' })
      .closest('article');
    expect(within(shared as HTMLElement).getByText('Viewer')).toBeInTheDocument();
  });

  it('searches as you type and explains when nothing matches', async () => {
    const calls = fakeApi([project()]);
    const { user } = renderApp('/projects');
    await screen.findByRole('link', { name: 'AI adoption in Ghanaian SMEs' });

    await user.type(screen.getByRole('searchbox', { name: 'Search projects' }), 'zebra');

    expect(
      await screen.findByRole('heading', { name: 'No projects match “zebra”' }),
    ).toBeInTheDocument();
    expect(calls.some((call) => call.url === '/projects' && call.params?.q === 'zebra')).toBe(true);
  });

  it('creates a project and opens its workspace', async () => {
    const calls = fakeApi([]);
    const { user, router } = renderApp('/projects');

    await user.click(await screen.findByRole('button', { name: 'New project' }));
    const dialog = await screen.findByRole('dialog', { name: 'New project' });
    await user.type(within(dialog).getByLabelText(/^Title/), 'Remote work');
    await user.type(within(dialog).getByLabelText(/^Research question/), 'Does remote work help?');
    const disciplines = within(dialog).getByLabelText(/^Disciplines/);
    await user.type(disciplines, 'Public health,Sociology{Enter}Demography{Enter}');
    await user.click(within(dialog).getByRole('button', { name: 'Remove Sociology' }));
    expect(within(dialog).queryByText('Sociology')).not.toBeInTheDocument();
    await user.click(within(dialog).getByRole('button', { name: 'Create project' }));

    await waitFor(() => expect(router.state.location.pathname).toBe('/projects/p9/sources'));
    const post = calls.find((call) => call.url === '/projects' && call.method === 'post');
    expect(post?.body).toEqual({
      title: 'Remote work',
      research_question: 'Does remote work help?',
      disciplines: ['Public health', 'Demography'],
      language: 'en',
    });
    expect(
      await screen.findByRole('heading', { level: 1, name: 'Remote work' }),
    ).toBeInTheDocument();
  });

  it('asks for a title before creating', async () => {
    const calls = fakeApi([]);
    const { user } = renderApp('/projects');

    await user.click(await screen.findByRole('button', { name: 'New project' }));
    const dialog = await screen.findByRole('dialog', { name: 'New project' });
    await user.click(within(dialog).getByRole('button', { name: 'Create project' }));

    expect(await within(dialog).findByText('This field is required.')).toBeInTheDocument();
    expect(calls.some((call) => call.method === 'post' && call.url === '/projects')).toBe(false);
  });

  it('deletes only after the project name is typed', async () => {
    const calls = fakeApi([project()]);
    const { user } = renderApp('/projects');

    await user.click(
      await screen.findByRole('button', { name: 'Actions for AI adoption in Ghanaian SMEs' }),
    );
    await user.click(await screen.findByRole('menuitem', { name: 'Delete' }));
    const dialog = await screen.findByRole('dialog', {
      name: 'Delete “AI adoption in Ghanaian SMEs”?',
    });
    const confirm = within(dialog).getByRole('button', { name: 'Delete project' });
    expect(confirm).toBeDisabled();

    await user.type(within(dialog).getByLabelText('Project name'), 'AI adoption');
    expect(confirm).toBeDisabled();
    await user.type(within(dialog).getByLabelText('Project name'), ' in Ghanaian SMEs');
    expect(confirm).toBeEnabled();
    await user.click(confirm);

    await waitFor(() =>
      expect(calls.some((call) => call.method === 'delete' && call.url === '/projects/p1')).toBe(
        true,
      ),
    );
  });
});
