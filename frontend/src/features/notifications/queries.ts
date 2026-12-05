import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { listNotifications, markNotificationsRead, type NotificationQuery } from './api';

export const notificationKeys = {
  all: ['notifications'] as const,
  list: (query: NotificationQuery) => ['notifications', 'list', query] as const,
  unread: ['notifications', 'unread'] as const,
};

const BELL_POLL_MS = 60_000;

export function useNotifications(query: NotificationQuery) {
  return useQuery({
    queryKey: notificationKeys.list(query),
    queryFn: () => listNotifications(query),
    placeholderData: keepPreviousData,
  });
}

/** The bell's count: one tiny request a minute, and when the window regains focus. */
export function useUnreadCount() {
  return useQuery({
    queryKey: notificationKeys.unread,
    queryFn: async () => (await listNotifications({ per_page: 1 })).meta.unread,
    refetchInterval: BELL_POLL_MS,
    refetchOnWindowFocus: true,
  });
}

export function useMarkRead() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: (ids?: string[]) => markNotificationsRead(ids),
    onSuccess: (unread) => {
      client.setQueryData(notificationKeys.unread, unread);
      void client.invalidateQueries({ queryKey: notificationKeys.all });
    },
  });
}
