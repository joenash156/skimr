import { Bell } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Tooltip } from '@/components/ui/Tooltip';
import { cn } from '@/lib/cn';
import { useUnreadCount } from './queries';

/** The topbar bell (spec 5.3): opens Notifications and shows how many are unread. */
export function NotificationBell({ className }: { className?: string }) {
  const { t } = useTranslation();
  const unread = useUnreadCount().data ?? 0;
  const label =
    unread > 0 ? t('nav.notifications_unread', { count: unread }) : t('nav.notifications');

  return (
    <Tooltip content={label} side="bottom">
      <Link
        to="/notifications"
        aria-label={label}
        className={cn(
          'relative inline-flex size-11 shrink-0 items-center justify-center rounded-control text-muted hover:bg-surface-2 hover:text-fg',
          className,
        )}
      >
        <Bell aria-hidden="true" className="size-5" />
        {unread > 0 && (
          <span
            aria-hidden="true"
            className="absolute end-1.5 top-1.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-primary px-1 text-[10px] leading-none font-semibold text-primary-fg"
          >
            {unread > 99 ? '99+' : unread}
          </span>
        )}
      </Link>
    </Tooltip>
  );
}
