import { screen, within } from '@testing-library/react';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { safePublicPath } from '@/features/auth/pages/LogoutPage';
import { tokenStore } from '@/lib/auth/tokenStore';
import { apiError, mockApi, respond, session } from '@/test/mockAdapter';
import { loadTranslations } from '@/test/render';
import { meFixture, renderApp } from '@/test/renderApp';

vi.mock('@marsidev/react-turnstile', () => import('@/test/turnstileMock'));

beforeAll(async () => {
  await Promise.all([
    loadTranslations(['common', 'overview', 'projects', 'sources']),
    import('./OverviewPage'),
  ]);
});
beforeEach(() => tokenStore.clear());

describe('Overview (spec 5.3)', () => {
  it('leads with the stat cards from GET /me/overview', async () => {
    mockApi((config) => {
      if (config.url === '/auth/refresh') return respond(config, 200, session('t'));
      if (config.url === '/me') return respond(config, 200, { data: meFixture() });
      if (config.url === '/me/overview') {
        return respond(config, 200, {
          data: {
            projects: 4,
            sources: 35,
            ready_sources: 31,
            findings: 1214,
            syntheses: 6,
            sources_by_type: [{ kind: 'journal_article', count: 22 }],
            sources_per_day: Array.from({ length: 30 }, (_, i) => ({
              day: `2026-11-${String(i + 1).padStart(2, '0')}`,
              count: i % 3,
            })),
          },
        });
      }
      return respond(config, 404, apiError('NOT_FOUND'));
    });
    renderApp('/');

    const stats = await screen.findByRole('region', { name: 'Your research at a glance' });
    expect(await within(stats).findByText('1,214')).toBeInTheDocument();
    expect(within(stats).getByText('31 ready')).toBeInTheDocument();
    expect(within(stats).getByText('Syntheses')).toBeInTheDocument();
  });
});

describe('logout destination', () => {
  it('only returns to public-site paths', () => {
    expect(safePublicPath('/fr/features')).toBe('/fr/features');
    expect(safePublicPath('/es/')).toBe('/es/');
    expect(safePublicPath('https://evil.example/')).toBe('/en/');
    expect(safePublicPath('//evil.example')).toBe('/en/');
    expect(safePublicPath('/app/projects')).toBe('/en/');
    expect(safePublicPath(null)).toBe('/en/');
  });
});
