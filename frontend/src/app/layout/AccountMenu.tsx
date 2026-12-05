import {
  Bell,
  ExternalLink,
  FolderKanban,
  LayoutDashboard,
  LogOut,
  Settings,
  type LucideIcon,
} from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { Avatar } from '@/components/ui/Avatar';
import { Badge } from '@/components/ui/Badge';
import { Popover } from '@/components/ui/Popover';
import { useAuth } from '@/lib/auth/useAuth';
import { cn } from '@/lib/cn';
import { isSupportedLanguage } from '@/lib/i18n';
import { LanguageSwitcher } from './LanguageSwitcher';
import { ThemeSwitcher } from './ThemeSwitcher';

const ROW =
  'anim-host flex h-9 w-full items-center gap-2.5 rounded-lg px-2.5 text-start text-sm transition-colors pointer-coarse:h-11';
const ITEM = cn(ROW, 'text-fg hover:bg-surface-2 focus-visible:bg-surface-2');
const ICON = 'icon-redraw size-4 shrink-0 text-muted';

/**
 * The avatar menu (spec 5.3): who is signed in, where to go, display settings
 * on small screens, the public site and signing out.
 */
export function AccountMenu() {
  const { t, i18n } = useTranslation();
  const { user, signOut } = useAuth();
  const navigate = useNavigate();
  if (!user) return null;

  const name = `${user.first_name} ${user.last_name}`;
  const lang = isSupportedLanguage(i18n.language) ? i18n.language : 'en';
  const links: { to: string; label: string; icon: LucideIcon }[] = [
    { to: '/', label: t('nav.overview'), icon: LayoutDashboard },
    { to: '/projects', label: t('nav.projects'), icon: FolderKanban },
    { to: '/notifications', label: t('nav.notifications'), icon: Bell },
    { to: '/settings', label: t('nav.settings'), icon: Settings },
  ];

  return (
    <Popover
      label={t('account.menu_label')}
      trigger={
        <button
          type="button"
          aria-label={t('account.menu_label')}
          className="inline-flex size-9 shrink-0 items-center justify-center rounded-full ring-offset-2 ring-offset-bg transition-shadow hover:ring-2 hover:ring-border data-[state=open]:ring-2 data-[state=open]:ring-primary pointer-coarse:size-11"
        >
          <Avatar name={name} src={user.avatar_url} size="sm" />
        </button>
      }
    >
      {(close) => (
        // -m-1.5 trims the popover's 12 px padding to 6 px, menu-style.
        <div className="-m-1.5 flex flex-col">
          <div className="flex items-center gap-3 rounded-lg bg-surface px-3 py-3">
            <Avatar name={name} src={user.avatar_url} />
            <div className="min-w-0 flex-1">
              <p className="truncate text-sm font-semibold">{name}</p>
              <p className="truncate text-xs text-muted">{user.email}</p>
            </div>
            {user.role !== 'user' && <Badge tone="primary">{t(`roles.${user.role}`)}</Badge>}
          </div>

          <nav aria-label={t('account.menu_label')} className="flex flex-col gap-0.5 py-1.5">
            {links.map(({ to, label, icon: Icon }) => (
              <Link key={to} to={to} className={ITEM} onClick={close}>
                <Icon aria-hidden="true" className={ICON} />
                {label}
              </Link>
            ))}
          </nav>

          <div className="flex flex-col gap-3 border-t border-border px-1.5 py-3 md:hidden">
            <ThemeSwitcher showLegend fullWidth />
            <div className="sm:hidden">
              <p className="mb-2 text-xs font-semibold tracking-[0.06em] text-subtle uppercase">
                {t('language.label')}
              </p>
              <LanguageSwitcher variant="list" />
            </div>
          </div>

          <div className="flex flex-col gap-0.5 border-t border-border pt-1.5">
            <a
              href={`/${lang}/`}
              target="_blank"
              rel="noopener noreferrer"
              className={ITEM}
              onClick={close}
            >
              <ExternalLink aria-hidden="true" className={ICON} />
              {t('account.view_site')}
            </a>
            <button
              type="button"
              className={cn(ROW, 'text-danger hover:bg-danger/10 focus-visible:bg-danger/10')}
              onClick={() => {
                close();
                void signOut().finally(() => navigate('/login', { replace: true }));
              }}
            >
              <LogOut aria-hidden="true" className="icon-redraw size-4 shrink-0" />
              {t('session.log_out')}
            </button>
          </div>
        </div>
      )}
    </Popover>
  );
}
