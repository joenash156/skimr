import { screen, waitFor, within } from '@testing-library/react';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { tokenStore } from '@/lib/auth/tokenStore';
import { apiError, mockApi, respond, session } from '@/test/mockAdapter';
import { loadTranslations } from '@/test/render';
import { meFixture, renderApp } from '@/test/renderApp';

vi.mock('@marsidev/react-turnstile', () => import('@/test/turnstileMock'));

beforeAll(async () => {
  await Promise.all([
    loadTranslations(['common', 'settings', 'export', 'auth']),
    import('./SettingsLayout'),
    import('./ProfilePage'),
    import('./NotificationsPage'),
    import('./SecurityPage'),
  ]);
});
beforeEach(() => {
  tokenStore.clear();
  localStorage.clear();
});

function fakeApi() {
  const calls: { method: string | undefined; url: string | undefined; data: unknown }[] = [];
  let me = meFixture();
  mockApi((config) => {
    const data: unknown = typeof config.data === 'string' ? JSON.parse(config.data) : config.data;
    calls.push({ method: config.method, url: config.url, data });
    if (config.url === '/auth/refresh') return respond(config, 200, session('t'));
    if (config.url === '/me' && config.method === 'get') return respond(config, 200, { data: me });
    if (config.url === '/me' && config.method === 'patch') {
      me = { ...me, ...(data as object) };
      return respond(config, 200, { data: me });
    }
    if (config.url === '/me/password') return respond(config, 204);
    return respond(config, 404, apiError('NOT_FOUND'));
  });
  return calls;
}

describe('Settings (spec 5.4)', () => {
  it('opens on Profile and saves only the fields that changed', async () => {
    const calls = fakeApi();
    const { user, router } = renderApp('/settings');

    const first = await screen.findByLabelText(/^First name/, {}, { timeout: 10_000 });
    expect(router.state.location.pathname).toBe('/settings/profile');
    expect(screen.getByRole('button', { name: 'Save changes' })).toBeDisabled();

    await user.clear(first);
    await user.type(first, 'Akosua');
    await user.click(screen.getByRole('button', { name: 'Save changes' }));

    await waitFor(() =>
      expect(calls.find((call) => call.method === 'patch')?.data).toEqual({ first_name: 'Akosua' }),
    );
    await waitFor(() =>
      expect(screen.getByRole('button', { name: 'Save changes' })).toBeDisabled(),
    );
  });

  it('saves a notification switch at once, and a password change signs you out', async () => {
    const calls = fakeApi();
    const { user, router } = renderApp('/settings/notifications');

    await user.click(
      await screen.findByRole('switch', { name: /Sources are ready/ }, { timeout: 10_000 }),
    );
    await waitFor(() =>
      expect(calls.find((call) => call.method === 'patch')?.data).toMatchObject({
        notification_prefs: { processing_done: false },
      }),
    );

    await user.click(screen.getByRole('link', { name: 'Security' }));
    const card = within(
      (await screen.findByRole('heading', { name: 'Password' })).closest('section') as HTMLElement,
    );
    await user.type(card.getByLabelText(/^Current password/), 'oldpassword1');
    await user.type(card.getByLabelText(/^New password/), 'newpassword22');
    await user.type(card.getByLabelText(/^Confirm new password/), 'newpassword22');
    await user.click(card.getByRole('button', { name: 'Change password' }));

    await waitFor(() => expect(router.state.location.pathname).toBe('/login'));
    expect(calls.find((call) => call.url === '/me/password')?.data).toEqual({
      current_password: 'oldpassword1',
      password: 'newpassword22',
      password_confirmation: 'newpassword22',
    });
  });
});
