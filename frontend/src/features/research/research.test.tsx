import { screen, waitFor, within } from '@testing-library/react';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { tokenStore } from '@/lib/auth/tokenStore';
import { apiError, mockApi, respond, session } from '@/test/mockAdapter';
import { loadTranslations } from '@/test/render';
import { meFixture, renderApp } from '@/test/renderApp';
import type { SourceRef } from './api';
import { METHOD_COLUMNS, methodsCsv } from './MethodsTab';
import { highlightParts } from './SearchTab';

vi.mock('@marsidev/react-turnstile', () => import('@/test/turnstileMock'));

// Load the lazy route modules up front: a cold import under a full parallel run
// can take longer than a findBy* wait, which made the first test in a file flaky.
beforeAll(async () => {
  await Promise.all([
    loadTranslations(['common', 'projects', 'sources', 'research']),
    import('@/features/projects/workspace/ProjectWorkspace'),
    import('./SearchTab'),
    import('./ThemesTab'),
    import('./SynthesisTab'),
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
  source_count: 3,
  ready_count: 3,
  processing_count: 0,
  created_at: '2026-12-01T09:00:00+00:00',
  updated_at: '2026-12-03T09:00:00+00:00',
};

const REF: SourceRef = {
  id: 's1',
  title: 'Barriers to AI adoption among SMEs in Ghana',
  source_type: 'pdf',
  work_type: 'journal_article',
  status: 'ready',
  year: 2024,
  first_author: 'Mensah',
  author_count: 2,
};

const FINDING = {
  text: 'Cost was the main barrier for 62% of firms.',
  quote: '62% of respondents cited cost as the primary barrier',
  page: 6,
  section_kind: 'results',
  needs_review: false,
  source: REF,
};

function job(status: string, progress = 0) {
  return {
    id: 'j9',
    type: 'cluster_project',
    status,
    progress,
    error_code: null,
    source_id: null,
    created_at: '2026-12-03T09:00:00+00:00',
    finished_at: status === 'succeeded' ? '2026-12-03T09:01:00+00:00' : null,
  };
}

type Handler = (config: {
  url?: string;
  method?: string;
  data?: unknown;
  params?: unknown;
}) => { status: number; body: unknown } | undefined;

function fakeApi(extra: Handler) {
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
    if (config.url === '/me') return respond(config, 200, { data: meFixture() });
    if (config.url === '/ai/warmup') return respond(config, 200, { data: { ready: true } });
    if (config.url === '/projects/p1') return respond(config, 200, { data: PROJECT });
    const answer = extra({
      url: config.url,
      method: config.method,
      data: body,
      params: config.params,
    });
    if (answer) return respond(config, answer.status, answer.body);
    return respond(config, 404, apiError('NOT_FOUND'));
  });
  return calls;
}

describe('research helpers', () => {
  it('splits a snippet into plain and highlighted parts, ignoring bad ranges', () => {
    expect(
      highlightParts('cost was the main barrier', [
        [0, 4],
        [13, 17],
        [2, 3],
        [30, 40],
      ]),
    ).toEqual([
      { text: 'cost', marked: true },
      { text: ' was the ', marked: false },
      { text: 'main', marked: true },
      { text: ' barrier', marked: false },
    ]);
  });

  it('exports the methods table as CSV with every value quoted', () => {
    const cell = (value: string) => ({ value, quote: null, page: null });
    const row = {
      source: { ...REF, title: 'Study "A", Ghana' },
      status: 'ok' as const,
      design: cell('survey'),
      sample_size: cell('312'),
      countries: cell('GH'),
      period: cell('2021–2022'),
      data_collection: null,
      analysis: null,
      population: null,
      key_finding: cell('Cost, then skills'),
    };
    const headers = {
      source: 'Source',
      ...Object.fromEntries(METHOD_COLUMNS.map((c) => [c, c])),
    } as Parameters<typeof methodsCsv>[1];
    const csv = methodsCsv([row], headers);
    expect(csv.split('\r\n')[1]).toBe(
      '"Study ""A"", Ghana","survey","312","GH","2021–2022","","","Cost, then skills"',
    );
  });
});

describe('Search tab (F08)', () => {
  it('shows ranked passages with highlights, and opens the passage from its chip', async () => {
    const calls = fakeApi(({ url }) =>
      url === '/projects/p1/search'
        ? {
            status: 200,
            body: {
              data: [
                {
                  source: REF,
                  page: 6,
                  section_kind: 'results',
                  text: FINDING.quote,
                  highlights: [[25, 29]],
                  score: 0.87,
                },
              ],
            },
          }
        : undefined,
    );
    const { user } = renderApp('/projects/p1/search');

    await user.type(
      await screen.findByRole('searchbox', { name: 'Search question' }),
      'cost barrier',
    );
    await user.click(screen.getByRole('button', { name: 'Search' }));

    const results = await screen.findByRole('list', { name: '1 result' });
    expect(within(results).getByText('cost', { selector: 'mark' })).toBeInTheDocument();
    expect(within(results).getByText('87% match')).toBeInTheDocument();
    expect(calls.find((call) => call.url === '/projects/p1/search')?.params).toEqual({
      q: 'cost barrier',
    });

    await user.click(
      within(results).getByRole('button', {
        name: /Open source passage: Mensah et al. 2024 · p. 6/,
      }),
    );
    const panel = await screen.findByRole('dialog', {
      name: 'Barriers to AI adoption among SMEs in Ghana',
    });
    expect(within(panel).getByText(`“${FINDING.quote}”`)).toBeInTheDocument();
    expect(within(panel).getByText('Section: Results')).toBeInTheDocument();
  });
});

describe('Themes tab (F09)', () => {
  it('runs clustering after a confirmation, polls the job, then shows the themes', async () => {
    let finished = false;
    const calls = fakeApi(({ url, method }) => {
      if (url === '/projects/p1/themes' && method === 'post')
        return { status: 202, body: { data: { job: job('running', 10) } } };
      if (url === '/jobs/j9') {
        finished = true;
        return { status: 200, body: { data: job('succeeded', 100) } };
      }
      if (url === '/projects/p1/themes') {
        return {
          status: 200,
          body: {
            data: finished
              ? {
                  run_no: 1,
                  generated_at: '2026-12-03T09:01:00+00:00',
                  themes: [
                    {
                      id: 't1',
                      name: 'Cost and infrastructure barriers',
                      description: 'Money and power cuts.',
                      user_renamed: false,
                      sources: [{ source: REF, score: 0.9 }],
                      quotes: [FINDING],
                    },
                  ],
                  unclustered: [],
                  job: null,
                }
              : { run_no: 0, generated_at: null, themes: [], unclustered: [], job: null },
          },
        };
      }
      return undefined;
    });
    const { user } = renderApp('/projects/p1/themes');

    expect(await screen.findByRole('heading', { name: 'No themes yet' })).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Find themes' }));
    const confirm = await screen.findByRole('dialog', { name: 'Find themes in your sources?' });
    expect(within(confirm).getByText(/1 of your daily AI requests/)).toBeInTheDocument();
    await user.click(within(confirm).getByRole('button', { name: 'Find themes' }));

    expect(
      await screen.findByRole('heading', { name: 'Cost and infrastructure barriers' }),
    ).toBeInTheDocument();
    expect(calls.some((call) => call.method === 'post' && call.url === '/projects/p1/themes')).toBe(
      true,
    );
  });
});

describe('Synthesis tab (F11)', () => {
  const synthesis = {
    id: 'y1',
    version: 2,
    language: 'en',
    created_at: '2026-12-03T09:00:00+00:00',
    dropped_count: 2,
    is_public: false,
    public_url: null,
    items: [
      { key: 0, kind: 'heading', theme_id: 't1', text: 'Cost and infrastructure barriers' },
      { key: 1, kind: 'finding', theme_id: 't1', text: FINDING.text, finding: FINDING },
      {
        key: 2,
        kind: 'interpretation',
        theme_id: 't1',
        text: 'Cost barriers dominate in survey-based studies.',
        supported_by: [1],
      },
    ],
  };

  it('tells findings and AI interpretations apart and links each interpretation to its findings', async () => {
    fakeApi(({ url }) => {
      if (url === '/projects/p1/syntheses')
        return { status: 200, body: { data: { versions: [synthesis], job: null } } };
      if (url === '/projects/p1/syntheses/y1') return { status: 200, body: { data: synthesis } };
      return undefined;
    });
    renderApp('/projects/p1/synthesis');

    const interpretation = await screen.findByRole('complementary', { name: 'AI interpretation' });
    expect(
      within(interpretation).getByText('Cost barriers dominate in survey-based studies.'),
    ).toBeInTheDocument();
    expect(within(interpretation).getByRole('link', { name: '1' })).toHaveAttribute(
      'href',
      '#finding-1',
    );
    expect(screen.getByText(FINDING.text, { exact: false }).closest('#finding-1')).not.toBeNull();
    expect(screen.getByText(/2 unsupported statements were removed/)).toBeInTheDocument();
  });

  it('adds a note after a section', async () => {
    const calls = fakeApi(({ url, method, data }) => {
      if (url === '/projects/p1/syntheses')
        return { status: 200, body: { data: { versions: [synthesis], job: null } } };
      if (url === '/projects/p1/syntheses/y1' && method === 'patch') {
        const note = {
          key: 3,
          kind: 'user_text',
          theme_id: 't1',
          text: (data as { operations: { text: string }[] }).operations[0]?.text,
        };
        return { status: 200, body: { data: { ...synthesis, items: [...synthesis.items, note] } } };
      }
      if (url === '/projects/p1/syntheses/y1') return { status: 200, body: { data: synthesis } };
      return undefined;
    });
    const { user } = renderApp('/projects/p1/synthesis');

    await user.click(await screen.findByRole('button', { name: 'Add a note' }));
    await user.type(screen.getByLabelText('New note'), 'Both use the 2021 survey.');
    await user.click(screen.getByRole('button', { name: 'Save' }));

    expect(await screen.findByText('Both use the 2021 survey.')).toBeInTheDocument();
    await waitFor(() =>
      expect(calls.find((call) => call.method === 'patch')?.body).toEqual({
        operations: [{ op: 'add_note', after_key: 2, text: 'Both use the 2021 survey.' }],
      }),
    );
  });
});
