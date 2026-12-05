import { fireEvent, screen, waitFor, within } from '@testing-library/react';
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
    loadTranslations(['common', 'projects', 'sources']),
    import('@/features/projects/workspace/ProjectWorkspace'),
    import('./SourcesTab'),
  ]);
});
beforeEach(() => {
  tokenStore.clear();
  localStorage.clear();
});

const PROJECT = {
  id: 'p1',
  title: 'AI adoption in Ghanaian SMEs',
  research_question: null,
  disciplines: [],
  language: 'en',
  status: 'active',
  role: 'owner',
  source_count: 1,
  ready_count: 0,
  processing_count: 1,
  created_at: '2026-12-01T09:00:00+00:00',
  updated_at: '2026-12-03T09:00:00+00:00',
};

function job(status: string, progress: number) {
  return {
    id: 'j1',
    type: 'extract_source',
    status,
    progress,
    error_code: null,
    source_id: 's1',
    created_at: '2026-12-03T09:00:00+00:00',
    finished_at: status === 'succeeded' ? '2026-12-03T09:01:00+00:00' : null,
  };
}

function source(overrides: Record<string, unknown> = {}) {
  return {
    id: 's1',
    project_id: 'p1',
    source_type: 'pdf',
    work_type: 'journal_article',
    title: 'Cost barriers to AI in SMEs',
    authors: [{ given: 'Ama', family: 'Mensah' }],
    year: 2024,
    venue: 'Journal of African Business',
    status: 'processing',
    error_code: null,
    error_message: null,
    job: job('running', 30),
    created_at: '2026-12-03T09:00:00+00:00',
    updated_at: '2026-12-03T09:00:00+00:00',
    ...overrides,
  };
}

interface Options {
  role?: string;
  /** What GET /jobs/j1 answers. */
  jobStatus?: string;
}

function fakeApi({ role = 'owner', jobStatus = 'succeeded' }: Options = {}) {
  const calls: { method: string | undefined; url: string | undefined; data: unknown }[] = [];
  let finished = false;
  mockApi((config) => {
    calls.push({ method: config.method, url: config.url, data: config.data });
    if (config.url === '/auth/refresh') return respond(config, 200, session('t'));
    if (config.url === '/me') return respond(config, 200, { data: meFixture() });
    if (config.url === '/ai/warmup') return respond(config, 200, { data: { ready: true } });
    if (config.url === '/projects/p1') return respond(config, 200, { data: { ...PROJECT, role } });
    if (config.url === '/jobs/j1') {
      finished = jobStatus === 'succeeded';
      return respond(config, 200, { data: job(jobStatus, finished ? 100 : 60) });
    }
    if (config.url === '/projects/p1/sources' && config.method === 'get') {
      const current = finished ? source({ status: 'ready', job: job('succeeded', 100) }) : source();
      return respond(config, 200, { data: [current] });
    }
    if (config.url === '/projects/p1/sources' && config.method === 'post') {
      return respond(config, 201, {
        data: { source: source({ id: 's2', title: 'paper' }), job: job('queued', 0) },
      });
    }
    return respond(config, 404, apiError('NOT_FOUND'));
  });
  return calls;
}

describe('Sources tab (spec 5.3, F06)', () => {
  it('polls the running job and shows the source as ready when it finishes', async () => {
    const calls = fakeApi();
    renderApp('/projects/p1');

    // The first render in this file can be slow under a full parallel run.
    const list = await screen.findByRole(
      'list',
      { name: 'Sources in this project' },
      { timeout: 10_000 },
    );
    expect(within(list).getByText('Cost barriers to AI in SMEs')).toBeInTheDocument();
    expect(within(list).getByText('Journal paper')).toBeInTheDocument();
    expect(within(list).getByText('Mensah · Journal of African Business')).toBeInTheDocument();

    expect(await within(list).findByText('Ready')).toBeInTheDocument();
    expect(calls.some((call) => call.url === '/jobs/j1')).toBe(true);
  });

  it('shows live progress while the job runs', async () => {
    fakeApi({ jobStatus: 'running' });
    renderApp('/projects/p1/sources');

    expect(await screen.findByText('Processing 60%')).toBeInTheDocument();
    expect(screen.getByRole('progressbar', { name: 'Processing' })).toHaveAttribute(
      'aria-valuenow',
      '60',
    );
  });

  it('checks files before uploading and sends PDFs as multipart', async () => {
    const calls = fakeApi({ jobStatus: 'running' });
    const { user } = renderApp('/projects/p1/sources');

    await user.click(await screen.findByRole('button', { name: /Add source/ }));
    await user.click(await screen.findByRole('menuitem', { name: /Upload PDF/ }));
    const dialog = await screen.findByRole('dialog', { name: 'Upload PDFs' });

    const pdf = new File(['%PDF-1.7'], 'paper.pdf', { type: 'application/pdf' });
    const image = new File(['x'], 'photo.png', { type: 'image/png' });
    // fireEvent, not user.upload: user-event drops files the input's `accept` excludes,
    // and this checks our own message for a dropped-in non-PDF.
    fireEvent.change(within(dialog).getByLabelText('choose files'), {
      target: { files: [pdf, image] },
    });
    expect(within(dialog).getByText('Not a PDF')).toBeInTheDocument();

    await user.click(within(dialog).getByRole('button', { name: 'Upload 1 file' }));

    expect(await within(dialog).findByText('Added')).toBeInTheDocument();
    const post = calls.find(
      (call) => call.method === 'post' && call.url === '/projects/p1/sources',
    );
    expect(post?.data).toBeInstanceOf(FormData);
    expect((post?.data as FormData).get('type')).toBe('pdf');
    expect(((post?.data as FormData).get('file') as File).name).toBe('paper.pdf');
  });

  it('is read-only for viewers', async () => {
    fakeApi({ role: 'viewer', jobStatus: 'running' });
    renderApp('/projects/p1/sources');

    expect(
      await screen.findByText('You can view this project, but not change it.'),
    ).toBeInTheDocument();
    await screen.findByRole('list', { name: 'Sources in this project' });
    expect(screen.queryByRole('button', { name: /Add source/ })).not.toBeInTheDocument();
  });
});

describe('project workspace', () => {
  it('sends unknown project ids to a not-found message', async () => {
    mockApi((config) => {
      if (config.url === '/auth/refresh') return respond(config, 200, session('t'));
      if (config.url === '/me') return respond(config, 200, { data: meFixture() });
      if (config.url === '/ai/warmup') return respond(config, 200, { data: { ready: true } });
      return respond(config, 404, apiError('NOT_FOUND'));
    });
    renderApp('/projects/nope');

    expect(await screen.findByRole('heading', { name: 'Project not found' })).toBeInTheDocument();
  });

  it('opens the sources tab by default and links every tab', async () => {
    fakeApi({ jobStatus: 'running' });
    const { router } = renderApp('/projects/p1');

    await waitFor(() => expect(router.state.location.pathname).toBe('/projects/p1/sources'));
    const tabs = within(await screen.findByRole('navigation', { name: 'Project sections' }));
    expect(tabs.getByRole('link', { name: 'Synthesis' })).toHaveAttribute(
      'href',
      '/projects/p1/synthesis',
    );
    await waitFor(() =>
      expect(tabs.getByRole('link', { name: 'Sources' })).toHaveAttribute('aria-current', 'page'),
    );
  });
});
