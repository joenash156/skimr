import { screen, waitFor, within } from '@testing-library/react';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { nodeSize } from '@/features/research/CitationsTab';
import { normalizeLink } from '@/features/sources/AddLinkDialog';
import { tokenStore } from '@/lib/auth/tokenStore';
import { apiError, mockApi, respond, session } from '@/test/mockAdapter';
import { loadTranslations } from '@/test/render';
import { meFixture, renderApp } from '@/test/renderApp';

vi.mock('@marsidev/react-turnstile', () => import('@/test/turnstileMock'));

beforeAll(async () => {
  await Promise.all([
    loadTranslations(['common', 'projects', 'sources', 'research', 'discover']),
    import('@/features/projects/workspace/ProjectWorkspace'),
    import('@/features/sources/SourcesTab'),
    import('./FindSourcesTab'),
    import('@/features/research/CitationsTab'),
  ]);
});
beforeEach(() => {
  tokenStore.clear();
  localStorage.clear();
});

const PROJECT = {
  id: 'p1',
  title: 'AI adoption in Ghanaian SMEs',
  research_question: 'What stops small firms adopting AI?',
  discipline: null,
  language: 'en',
  status: 'active',
  role: 'owner',
  source_count: 1,
  ready_count: 0,
  processing_count: 0,
  created_at: '2026-12-01T09:00:00+00:00',
  updated_at: '2026-12-03T09:00:00+00:00',
};

const FEATURES = {
  upload_images: false,
  add_link: true,
  paste_text: true,
  discover: true,
  chat: false,
};

const WORK = {
  openalex_id: 'W123',
  doi: '10.1/x',
  title: 'Digital skills and AI uptake in West African firms',
  authors: ['Mariam Diallo', 'Ibrahim Kone'],
  year: 2023,
  venue: 'Information Technology for Development',
  cited_by_count: 1240,
  open_access: true,
  abstract: 'We survey 204 firms.',
  relevance: 0.82,
  in_project: false,
  url: null,
};

type Answer = { status: number; body: unknown } | undefined;

function fakeApi(
  extra: (config: { url?: string; method?: string; body: unknown; params: unknown }) => Answer,
) {
  const calls: {
    method: string | undefined;
    url: string | undefined;
    body: unknown;
    params: unknown;
  }[] = [];
  mockApi((config) => {
    const body = typeof config.data === 'string' ? JSON.parse(config.data) : null;
    calls.push({ method: config.method, url: config.url, body, params: config.params });
    if (config.url === '/auth/refresh') return respond(config, 200, session('t'));
    if (config.url === '/me')
      return respond(config, 200, { data: meFixture({ features: FEATURES }) });
    if (config.url === '/ai/warmup') return respond(config, 200, { data: { ready: true } });
    if (config.url === '/projects/p1') return respond(config, 200, { data: PROJECT });
    const answer = extra({ url: config.url, method: config.method, body, params: config.params });
    if (answer) return respond(config, answer.status, answer.body);
    return respond(config, 404, apiError('NOT_FOUND'));
  });
  return calls;
}

function source(overrides: Record<string, unknown> = {}) {
  return {
    id: 's1',
    project_id: 'p1',
    source_type: 'url',
    work_type: 'web_page',
    title: 'Members-only market report',
    authors: [],
    year: null,
    url: 'https://example.org/report',
    status: 'unreadable',
    error_code: 'login_required',
    error_message: null,
    job: null,
    created_at: '2026-12-03T09:00:00+00:00',
    updated_at: '2026-12-03T09:00:00+00:00',
    ...overrides,
  };
}

describe('helpers', () => {
  it('accepts DOIs, bare domains and full URLs, and refuses nonsense', () => {
    expect(normalizeLink('doi:10.1234/abcd.5678')).toBe('https://doi.org/10.1234/abcd.5678');
    expect(normalizeLink('10.1234/abcd')).toBe('https://doi.org/10.1234/abcd');
    expect(normalizeLink('arxiv.org/abs/2401.01234')).toBe('https://arxiv.org/abs/2401.01234');
    expect(normalizeLink('not a link')).toBeNull();
    expect(normalizeLink('')).toBeNull();
  });

  it('sizes citation-map nodes on a log scale', () => {
    expect(nodeSize(0)).toBe(22);
    expect(nodeSize(1000)).toBe(60);
    expect(nodeSize(10)).toBeLessThan(nodeSize(100));
  });
});

describe('links and pasted text (F23)', () => {
  it('adds a DOI as a link source', async () => {
    const calls = fakeApi(({ url, method }) => {
      if (url === '/projects/p1/sources' && method === 'get')
        return { status: 200, body: { data: [] } };
      if (url === '/projects/p1/sources' && method === 'post') {
        return {
          status: 201,
          body: {
            data: {
              source: source({ status: 'processing' }),
              job: {
                id: 'j1',
                type: 'extract_source',
                status: 'queued',
                progress: 0,
                error_code: null,
                source_id: 's1',
                created_at: '2026-12-03T09:00:00+00:00',
                finished_at: null,
              },
            },
          },
        };
      }
      return undefined;
    });
    const { user } = renderApp('/projects/p1/sources');

    await user.click(await screen.findByRole('button', { name: /Add source/ }));
    await user.click(await screen.findByRole('menuitem', { name: /Add a link/ }));
    const dialog = await screen.findByRole('dialog', { name: 'Add a link' });
    await user.type(within(dialog).getByLabelText(/^Link/), 'doi:10.1234/abcd.5678');
    await user.click(within(dialog).getByRole('button', { name: 'Add link' }));

    await waitFor(() =>
      expect(
        calls.find((call) => call.method === 'post' && call.url === '/projects/p1/sources')?.body,
      ).toEqual({
        type: 'url',
        url: 'https://doi.org/10.1234/abcd.5678',
      }),
    );
  });

  it('offers upload or paste for an unreadable page, pre-filling the paste form', async () => {
    fakeApi(({ url, method }) =>
      url === '/projects/p1/sources' && method === 'get'
        ? { status: 200, body: { data: [source()] } }
        : undefined,
    );
    const { user } = renderApp('/projects/p1/sources');

    expect(await screen.findByText("We couldn't read this page.")).toBeInTheDocument();
    expect(screen.getByText('The page needs a login or a subscription.')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Paste text' }));

    const dialog = await screen.findByRole('dialog', { name: 'Paste text' });
    expect(within(dialog).getByLabelText(/^Title/)).toHaveValue('Members-only market report');
    expect(within(dialog).getByLabelText(/^Link to the original/)).toHaveValue(
      'https://example.org/report',
    );
  });
});

describe('Find sources (F16, F21)', () => {
  it('runs a suggested search and adds an open-access paper', async () => {
    const calls = fakeApi(({ url, method }) => {
      if (url === '/projects/p1/suggestions/queries' && method === 'get') {
        return {
          status: 200,
          body: {
            data: {
              queries: ['AI adoption SMEs Ghana'],
              generated_at: '2026-12-03T09:00:00+00:00',
              job: null,
            },
          },
        };
      }
      if (url === '/discover')
        return { status: 200, body: { data: [WORK], meta: { page: 1, per_page: 20, total: 1 } } };
      if (url === '/projects/p1/discover/add')
        return {
          status: 201,
          body: { data: { source: source({ status: 'processing' }), job: null } },
        };
      if (url === '/projects/p1/sources') return { status: 200, body: { data: [] } };
      return undefined;
    });
    const { user } = renderApp('/projects/p1/find');

    await user.click(await screen.findByRole('button', { name: /AI adoption SMEs Ghana/ }));
    const results = await screen.findByRole('list', { name: 'Papers found' });
    expect(
      within(results).getByText('Digital skills and AI uptake in West African firms'),
    ).toBeInTheDocument();
    expect(within(results).getByText('Open access')).toBeInTheDocument();
    expect(within(results).getByText('82% relevant')).toBeInTheDocument();
    expect(calls.find((call) => call.url === '/discover')?.params).toEqual({
      q: 'AI adoption SMEs Ghana',
      project_id: 'p1',
    });

    await user.click(within(results).getByRole('button', { name: /Add to project/ }));
    expect(await within(results).findByText('In project')).toBeInTheDocument();
    expect(calls.find((call) => call.url === '/projects/p1/discover/add')?.body).toEqual({
      openalex_id: 'W123',
    });
  });
});

describe('Citation map (F13)', () => {
  it('lists the most cited sources and offers a table view', async () => {
    const node = (id: string, title: string, inDegree: number) => ({
      id,
      title,
      year: 2024,
      source_type: 'pdf',
      work_type: 'journal_article',
      status: 'ready',
      theme_id: 't1',
      theme_name: 'Cost barriers',
      cited_by_count: 40,
      in_degree: inDegree,
      betweenness: 0,
    });
    fakeApi(({ url }) =>
      url === '/projects/p1/citations'
        ? {
            status: 200,
            body: {
              data: {
                nodes: [node('a', 'Paper A', 2), node('b', 'Paper B', 0), node('c', 'Paper C', 0)],
                edges: [
                  { source: 'b', target: 'a' },
                  { source: 'c', target: 'a' },
                ],
                generated_at: '2026-12-03T09:00:00+00:00',
                job: null,
              },
            },
          }
        : undefined,
    );
    const { user } = renderApp('/projects/p1/citations');

    expect(
      await screen.findByRole('heading', { name: 'Most cited in this set' }),
    ).toBeInTheDocument();
    expect(screen.getByText('Cited by 2 sources here')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Table' }));
    const table = screen.getByRole('table', { name: 'Citation map' });
    expect(within(table).getAllByRole('row')).toHaveLength(4);
  });
});
