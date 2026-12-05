import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  actOnUser,
  getAdminStats,
  getAdminUser,
  listAdminUsers,
  listAuditLogs,
  type AuditLogFilters,
} from './api';
import type { AdminUserAction, AdminUsersQuery } from './users/adminUsersMock';

export const adminKeys = {
  all: ['admin'] as const,
  userLists: () => ['admin', 'users', 'list'] as const,
  userList: (query: AdminUsersQuery) => ['admin', 'users', 'list', query] as const,
  user: (id: string) => ['admin', 'users', 'detail', id] as const,
  stats: (days: number) => ['admin', 'stats', days] as const,
  audit: (filters: AuditLogFilters, page: number) => ['admin', 'audit', filters, page] as const,
};

export function useAdminUsers(query: AdminUsersQuery) {
  return useQuery({
    queryKey: adminKeys.userList(query),
    queryFn: () => listAdminUsers(query),
    placeholderData: keepPreviousData,
  });
}

export function useAdminUser(id: string) {
  return useQuery({ queryKey: adminKeys.user(id), queryFn: () => getAdminUser(id) });
}

export function useUserAction(id: string) {
  const client = useQueryClient();
  return useMutation({
    mutationFn: ({ action, reason }: { action: AdminUserAction; reason: string }) =>
      actOnUser(id, action, reason),
    onSuccess: (user) => {
      client.setQueryData(adminKeys.user(id), user);
      void client.invalidateQueries({ queryKey: adminKeys.userLists() });
      void client.invalidateQueries({ queryKey: ['admin', 'audit'] });
    },
  });
}

export function useAdminStats(days: 7 | 30 | 90) {
  return useQuery({
    queryKey: adminKeys.stats(days),
    queryFn: () => getAdminStats(days),
    placeholderData: keepPreviousData,
  });
}

export const AUDIT_PER_PAGE = 50;

export function useAuditLogs(filters: AuditLogFilters, page: number) {
  return useQuery({
    queryKey: adminKeys.audit(filters, page),
    queryFn: () => listAuditLogs(filters, page, AUDIT_PER_PAGE),
    placeholderData: keepPreviousData,
  });
}
