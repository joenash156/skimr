import { screen, waitFor } from '@testing-library/react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { tokenStore } from '@/lib/auth/tokenStore';
import { apiError, mockApi, respond, session } from '@/test/mockAdapter';
import { loadTranslations } from '@/test/render';
import { meFixture, renderApp } from '@/test/renderApp';
import { fileNameFrom } from './api';

vi.mock('@marsidev/react-turnstile', () => import('@/test/turnstileMock'));

beforeAll(async () => {
  await Promise.all([
    loadTranslations(['common', 'projects', 'export']),
    import('@/features/projects/workspace/ProjectWorkspace'),
    import('./ExportTab'),
  ]);
});
beforeEach(() => {
  tokenStore.clear();
  localStorage.clear();
  URL.createObjectURL = vi.fn(() => 'blob:test');
  URL.revokeObjectURL = vi.fn();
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

const VERSION = {
  id: 's1',
  version: 1,
  language: 'en',
  created_at: '2026-12-04T09:00:00+00:00',
  dropped_count: 0,
  is_public: false,
};

function fakeApi({ versions = [VERSION], exportError = false } = {}) {
  const calls: { url: string | undefined; params: unknown }[] = [];
  mockApi((config) => {
    calls.push({ url: config.url, params: config.params });
    if (config.url === '/auth/refresh') return respond(config, 200, session('t'));
    if (config.url === '/me') return respond(config, 200, { data: meFixture() });
    if (config.url === '/ai/warmup') return respond(config, 200, { data: { ready: true } });
    if (config.url === '/projects/p1') return respond(config, 200, { data: PROJECT });
    if (config.url === '/projects/p1/syntheses') {
      return respond(config, 200, { data: { versions, job: null } });
    }
    if (config.url === '/projects/p1/export') {
      if (exportError) {
        const body = new Blob([
          JSON.stringify(apiError('SYNTHESIS_REQUIRED', 'Write a synthesis first.')),
        ]);
        return respond(config, 409, body);
      }
      return respond(config, 200, new Blob(['@article{x}']), {
        'content-disposition':
          'attachment; filename="ai-adoption-references.bib"; filename*=UTF-8\'\'ai-adoption-references.bib',
      });
    }
    return respond(config, 404, apiError('NOT_FOUND'));
  });
  return calls;
}

describe('Export tab (F17)', () => {
  it('downloads BibTeX and Word in the chosen citation style', async () => {
    const calls = fakeApi();
    const { user } = renderApp('/projects/p1/export');

    await screen.findByText('Synthesis version 1, written Dec 4, 2026.', {}, { timeout: 10_000 });
    await user.click(screen.getByRole('button', { name: 'BibTeX (.bib)' }));
    expect(await screen.findByText('Downloaded ai-adoption-references.bib.')).toBeInTheDocument();
    expect(URL.createObjectURL).toHaveBeenCalled();

    await user.selectOptions(screen.getByLabelText('Citation style'), 'harvard');
    await user.click(screen.getByRole('button', { name: 'Download .docx' }));
    await waitFor(() =>
      expect(
        calls.filter((call) => call.url === '/projects/p1/export').map((c) => c.params),
      ).toEqual([
        { format: 'bibtex', style: 'apa7' },
        { format: 'docx', style: 'harvard' },
      ]),
    );
  });

  it('shows the API message from an error body, and needs a synthesis for Word', async () => {
    fakeApi({ versions: [], exportError: true });
    const { user } = renderApp('/projects/p1/export');

    expect(
      await screen.findByText('There is no synthesis yet.', { exact: false }, { timeout: 10_000 }),
    ).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Download .docx' })).toBeDisabled();
    await user.click(screen.getByRole('button', { name: 'RIS (.ris)' }));
    expect(await screen.findByText('Write a synthesis first.')).toBeInTheDocument();
  });

  it('reads the file name from Content-Disposition', () => {
    expect(fileNameFrom('attachment; filename="a.bib"; filename*=UTF-8\'\'r%C3%A9f.bib', 'x')).toBe(
      'réf.bib',
    );
    expect(fileNameFrom('attachment; filename="a.bib"', 'x')).toBe('a.bib');
    expect(fileNameFrom(undefined, 'x')).toBe('x');
  });
});
