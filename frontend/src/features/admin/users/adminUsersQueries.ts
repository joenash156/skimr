import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type {
  AdminUserAction,
  AdminUserRole,
  AdminUsersDataSource,
  AdminUsersQuery,
} from './adminUsersMock';

const adminUsersRootKey = ['adminUsers'] as const;

export const adminUsersQueryKeys = {
  all: adminUsersRootKey,
  lists: () => [...adminUsersRootKey, 'list'] as const,
  list: (query: AdminUsersQuery) => [...adminUsersRootKey, 'list', query] as const,
  details: () => [...adminUsersRootKey, 'detail'] as const,
  detail: (id: string) => [...adminUsersRootKey, 'detail', id] as const,
};

export function useAdminUsersListQuery(dataSource: AdminUsersDataSource, query: AdminUsersQuery) {
  return useQuery({
    queryKey: adminUsersQueryKeys.list(query),
    queryFn: () => dataSource.listUsers(query),
  });
}

export function useAdminUserDetailQuery(dataSource: AdminUsersDataSource, id: string) {
  return useQuery({
    queryKey: adminUsersQueryKeys.detail(id),
    queryFn: () => dataSource.getUserDetail(id),
  });
}

export type AdminUserActionVariables = {
  action: AdminUserAction;
  actorRole: AdminUserRole;
  reason: string;
};

export function useAdminUserActionMutation(dataSource: AdminUsersDataSource, id: string) {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: ({ action, actorRole, reason }: AdminUserActionVariables) =>
      dataSource.performUserAction(id, action, actorRole, reason),
    onSuccess: async (result) => {
      if (result.ok) {
        await queryClient.invalidateQueries({ queryKey: adminUsersQueryKeys.all });
      }
    },
  });
}
