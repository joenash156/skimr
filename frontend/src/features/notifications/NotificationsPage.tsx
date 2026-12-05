import { BellOff, CheckCheck, FileCheck2, FileText, Sparkles, UserPlus, Users } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Card } from '@/components/ui/Card';
import { EmptyState } from '@/components/ui/EmptyState';
import { Skeleton } from '@/components/ui/Skeleton';
import { errorMessage } from '@/lib/api/errors';
import { cn } from '@/lib/cn';
import { formatRelative } from '@/lib/format';
import type { Notification } from './api';
import { useMarkRead, useNotifications } from './queries';

const PER_PAGE = 20;

/** Notifications (spec 5.3, R5): newest first, unread marked, each opens what it is about. */
export function NotificationsPage() {
  const { t } = useTranslation(['notifications', 'projects', 'common']);
  const [params, setParams] = useSearchParams();
  const page = Math.max(1, Number(params.get('page')) || 1);
  const unreadOnly = params.get('filter') === 'unread';
  const list = useNotifications({ page, per_page: PER_PAGE, unread: unreadOnly });
  const markRead = useMarkRead();
  const items = list.data?.items ?? [];
  const unread = list.data?.meta.unread ?? 0;
  const pages = Math.max(1, Math.ceil((list.data?.meta.total ?? 0) / PER_PAGE));

  const update = (changes: Record<string, string | null>) =>
    setParams((current) => {
      const next = new URLSearchParams(current);
      for (const [key, value] of Object.entries(changes)) {
        if (value === null) next.delete(key);
        else next.set(key, value);
      }
      return next;
    });

  return (
    <div className="flex flex-col gap-6">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="flex flex-col gap-1">
          <h1 className="text-2xl">{t('title')}</h1>
          <p className="text-sm text-muted">{t('description')}</p>
        </div>
        <Button
          variant="secondary"
          disabled={unread === 0}
          loading={markRead.isPending && markRead.variables === undefined}
          onClick={() => markRead.mutate(undefined)}
        >
          <CheckCheck aria-hidden="true" className="size-4" />
          {t('mark_all')}
        </Button>
      </div>

      <div role="group" aria-label={t('filter.label')} className="flex gap-2">
        {(['all', 'unread'] as const).map((filter) => {
          const active = (filter === 'unread') === unreadOnly;
          return (
            <Button
              key={filter}
              size="sm"
              variant={active ? 'primary' : 'secondary'}
              aria-pressed={active}
              onClick={() => update({ filter: filter === 'unread' ? 'unread' : null, page: null })}
            >
              {filter === 'unread' ? t('filter.unread_count', { count: unread }) : t('filter.all')}
            </Button>
          );
        })}
      </div>

      {list.isPending ? (
        <div className="flex flex-col gap-3">
          {Array.from({ length: 3 }, (_, index) => (
            <Skeleton key={index} className="h-16 w-full" />
          ))}
        </div>
      ) : list.isError ? (
        <Alert tone="danger">{errorMessage(list.error, t)}</Alert>
      ) : items.length === 0 ? (
        <EmptyState
          icon={BellOff}
          title={t(unreadOnly ? 'empty.unread_title' : 'empty.title')}
          description={t(unreadOnly ? 'empty.unread_body' : 'empty.body')}
        />
      ) : (
        <>
          <Card className="p-0">
            <ul className="flex flex-col divide-y divide-border">
              {items.map((notification) => (
                <li key={notification.id}>
                  <NotificationRow
                    notification={notification}
                    onOpen={() => {
                      if (!notification.read) markRead.mutate([notification.id]);
                    }}
                  />
                </li>
              ))}
            </ul>
          </Card>
          {pages > 1 && (
            <nav aria-label={t('pages')} className="flex items-center justify-center gap-3">
              <Button
                variant="secondary"
                size="sm"
                disabled={page <= 1}
                onClick={() => update({ page: page - 1 === 1 ? null : String(page - 1) })}
              >
                {t('projects:list.previous')}
              </Button>
              <span className="text-sm text-muted">
                {t('projects:list.page_status', { page, pages })}
              </span>
              <Button
                variant="secondary"
                size="sm"
                disabled={page >= pages}
                onClick={() => update({ page: String(page + 1) })}
              >
                {t('projects:list.next')}
              </Button>
            </nav>
          )}
        </>
      )}
    </div>
  );
}

const ICONS: Record<Notification['type'], LucideIcon> = {
  sources_ready: FileCheck2,
  synthesis_ready: Sparkles,
  project_invite: UserPlus,
  member_joined: Users,
};

function NotificationRow({
  notification,
  onOpen,
}: {
  notification: Notification;
  onOpen: () => void;
}) {
  const { t, i18n } = useTranslation('notifications');
  const { title, body } = describe(notification, t);
  const Icon = ICONS[notification.type] ?? FileText;

  return (
    <Link
      to={target(notification)}
      onClick={onOpen}
      className={cn(
        'flex items-start gap-3 px-4 py-3 hover:bg-surface-2 focus-visible:bg-surface-2',
        !notification.read && 'bg-primary-subtle/40',
      )}
    >
      <Icon aria-hidden="true" className="mt-0.5 size-5 shrink-0 text-primary" />
      <span className="flex min-w-0 flex-1 flex-col gap-0.5">
        <span className={cn('text-sm', !notification.read && 'font-semibold')}>{title}</span>
        {body && <span className="text-sm text-muted">{body}</span>}
        <span className="text-xs text-muted">
          <time dateTime={notification.created_at}>
            {formatRelative(notification.created_at, i18n.language)}
          </time>
        </span>
      </span>
      {!notification.read && (
        <span className="mt-1.5 flex shrink-0 items-center gap-1.5 text-xs font-medium text-primary">
          <span aria-hidden="true" className="size-2 rounded-full bg-primary" />
          <span className="sr-only">{t('unread')}</span>
        </span>
      )}
    </Link>
  );
}

type T = ReturnType<typeof useTranslation<'notifications'>>['t'];

/** The text, written here from type + data so it follows the interface language. */
function describe(notification: Notification, t: T): { title: string; body: string | null } {
  const data = notification.data;
  const project = data.project_title;
  const role = data.role === 'editor' ? t('role.editor') : t('role.viewer');
  switch (notification.type) {
    case 'sources_ready':
      return {
        title: t('types.sources_ready.title', { project }),
        body:
          (data.failed ?? 0) > 0
            ? t('types.sources_ready.body_failed', { ready: data.ready ?? 0, failed: data.failed })
            : t('types.sources_ready.body', { count: data.ready ?? 0 }),
      };
    case 'synthesis_ready':
      return {
        title: t('types.synthesis_ready.title', { version: data.version ?? 1 }),
        body: project,
      };
    case 'project_invite':
      return {
        title: t('types.project_invite.title', { name: data.inviter_name ?? '', project }),
        body: t('types.project_invite.body', { role }),
      };
    case 'member_joined':
      return {
        title: t('types.member_joined.title', { name: data.member_name ?? '', project }),
        body: t('types.member_joined.body', { role }),
      };
    default:
      return { title: project, body: null };
  }
}

/** Where a notification leads, inside the dashboard. */
export function target(notification: Notification): string {
  const id = notification.data.project_id;
  switch (notification.type) {
    case 'sources_ready':
      return id ? `/projects/${id}/sources` : '/projects';
    case 'synthesis_ready':
      return id ? `/projects/${id}/synthesis` : '/projects';
    case 'member_joined':
      return id ? `/projects/${id}/sharing` : '/projects';
    case 'project_invite': {
      // The emailed link is absolute (https://host/app/invitations/accept?token=...).
      try {
        const url = new URL(notification.data.link ?? '');
        return url.pathname.replace(/^\/app(?=\/)/, '') + url.search;
      } catch {
        return '/shared';
      }
    }
    default:
      return '/';
  }
}
