import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, renderHook, waitFor } from '@testing-library/react';
import type { PropsWithChildren } from 'react';
import { describe, expect, it } from 'vitest';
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
});
