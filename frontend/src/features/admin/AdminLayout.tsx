import { BarChart3, ScrollText, Users, type LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { NavLink, Outlet } from 'react-router';
import { cn } from '@/lib/cn';

const SECTIONS: { path: string; key: string; icon: LucideIcon }[] = [
  { path: 'users', key: 'users', icon: Users },
  { path: 'stats', key: 'stats', icon: BarChart3 },
  { path: 'audit-log', key: 'audit', icon: ScrollText },
];

/** /admin (spec 5.4, F12): a section row (users, stats, audit log) above the chosen section. */
export function AdminLayout() {
  const { t } = useTranslation('admin');

  return (
    <div className="mx-auto flex w-full max-w-6xl flex-col gap-6">
      <header className="flex flex-col gap-1">
        <h1 className="text-2xl font-semibold tracking-tight">{t('layout.title')}</h1>
        <p className="text-sm text-muted">{t('layout.description')}</p>
      </header>
      <nav aria-label={t('layout.sections_label')} className="-mx-4 overflow-x-auto px-4">
        <ul className="flex gap-1 border-b border-border">
          {SECTIONS.map(({ path, key, icon: Icon }) => (
            <li key={path}>
              <NavLink
                to={path}
                className={({ isActive }) =>
                  cn(
                    '-mb-px flex h-10 items-center gap-2 border-b-2 px-3 text-sm whitespace-nowrap transition-colors pointer-coarse:h-11',
                    isActive
                      ? 'border-fg font-medium text-fg'
                      : 'border-transparent text-muted hover:text-fg',
                  )
                }
              >
                <Icon aria-hidden="true" className="size-4 shrink-0" />
                {t(`layout.sections.${key}`)}
              </NavLink>
            </li>
          ))}
        </ul>
      </nav>
      <Outlet />
    </div>
  );
}
