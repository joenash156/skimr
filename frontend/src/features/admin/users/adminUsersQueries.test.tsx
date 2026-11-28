import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, renderHook, waitFor } from '@testing-library/react';
import type { PropsWithChildren } from 'react';
import { describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/api/errors';
import { MockAdminUsersDataSource } from './adminUsersMock';
import {
  useAdminUserActionMutation,
  useAdminUserDetailQuery,
  useAdminUsersListQuery,
} from './adminUsersQueries';

describe('admin users React Query hooks', () => {
  it('invalidates cached lists and details after a successful moderation action', async () => {
    const dataSource = new MockAdminUsersDataSource();
    const queryClient = new QueryClient({
      defaultOptions: { queries: { retry: false, staleTime: 30_000 } },
    });
    const wrapper = ({ children }: PropsWithChildren) => (
      <QueryClientProvider client={queryClient}>{children}</QueryClientProvider>
    );
    const userId = '3f2c9a1e-7b5d-4e8a-9c1f-2a6b8d0e4f17';
    const list = renderHook(
      () =>
        useAdminUsersListQuery(dataSource, {
          page: 1,
          perPage: 10,
          status: 'active',
        }),
      { wrapper },
    );
    const detail = renderHook(() => useAdminUserDetailQuery(dataSource, userId), { wrapper });
    const action = renderHook(() => useAdminUserActionMutation(dataSource, userId), { wrapper });

    await waitFor(() => {
      expect(list.result.current.data?.total).toBe(3);
      expect(detail.result.current.data?.status).toBe('active');
    });

    await act(async () => {
      await action.result.current.mutateAsync({
        action: 'suspend',
        actorRole: 'admin',
        reason: 'Reviewed request',
      });
    });

    await waitFor(() => {
      expect(list.result.current.data?.total).toBe(2);
      expect(detail.result.current.data?.status).toBe('suspended');
    });

    queryClient.clear();
  });

  it('does not invalidate cached user data when moderation is forbidden', async () => {
    const dataSource = new MockAdminUsersDataSource();
    const listUsers = vi.spyOn(dataSource, 'listUsers');
    const queryClient = new QueryClient({
      defaultOptions: { queries: { retry: false, staleTime: 30_000 } },
    });
    const wrapper = ({ children }: PropsWithChildren) => (
      <QueryClientProvider client={queryClient}>{children}</QueryClientProvider>
    );
    const adminId = '51cfc492-fd2f-4fa8-83b8-b592f47d3341';
    const list = renderHook(() => useAdminUsersListQuery(dataSource, { page: 1, perPage: 10 }), {
      wrapper,
    });
    const action = renderHook(() => useAdminUserActionMutation(dataSource, adminId), { wrapper });

    await waitFor(() => expect(list.result.current.data?.total).toBe(6));
    expect(listUsers).toHaveBeenCalledTimes(1);

    await expect(
      action.result.current.mutateAsync({
        action: 'suspend',
        actorRole: 'admin',
        reason: 'Reviewed request',
      }),
    ).resolves.toEqual({ ok: false, code: 'forbidden' });

    expect(listUsers).toHaveBeenCalledTimes(1);
    queryClient.clear();
  });

  it('preserves translated API errors for the screen to display', async () => {
    const dataSource = new MockAdminUsersDataSource();
    const apiError = new ApiError({
      code: 'FORBIDDEN',
      message: 'You do not have permission to perform this action.',
      status: 403,
    });
    vi.spyOn(dataSource, 'performUserAction').mockRejectedValue(apiError);
    const queryClient = new QueryClient({
      defaultOptions: { queries: { retry: false } },
    });
    const wrapper = ({ children }: PropsWithChildren) => (
      <QueryClientProvider client={queryClient}>{children}</QueryClientProvider>
    );
    const action = renderHook(
      () => useAdminUserActionMutation(dataSource, '3f2c9a1e-7b5d-4e8a-9c1f-2a6b8d0e4f17'),
      { wrapper },
    );

    await expect(
      action.result.current.mutateAsync({
        action: 'suspend',
        actorRole: 'admin',
        reason: 'Reviewed request',
      }),
    ).rejects.toBe(apiError);
    await waitFor(() =>
      expect(action.result.current.error?.message).toBe(
        'You do not have permission to perform this action.',
      ),
    );
    queryClient.clear();
  });
});
