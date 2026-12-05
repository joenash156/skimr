import { api } from '@/lib/api/client';
import type { components } from '@/lib/api/schema';

/** Notification endpoint calls (contract tag "Notifications", R5). Types come from openapi.yaml. */

export type Notification = components['schemas']['Notification'];
export type NotificationType = Notification['type'];

export interface NotificationPage {
  items: Notification[];
  meta: { page: number; per_page: number; total: number; unread: number };
}

export interface NotificationQuery {
  page?: number;
  per_page?: number;
  unread?: boolean;
}

export async function listNotifications(query: NotificationQuery = {}): Promise<NotificationPage> {
  const { data } = await api.get<{ data: Notification[]; meta: NotificationPage['meta'] }>(
    '/notifications',
    {
      params: {
        page: query.page,
        per_page: query.per_page,
        unread: query.unread ? 1 : undefined,
      },
    },
  );
  return { items: data.data, meta: data.meta };
}

/** Marks the given notifications as read, or all of them; returns how many are still unread. */
export async function markNotificationsRead(ids?: string[]): Promise<number> {
  const { data } = await api.patch<{ data: { unread: number } }>(
    '/notifications',
    ids ? { ids } : {},
  );
  return data.data.unread;
}
