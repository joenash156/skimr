import { Bell, Database, Palette, ShieldCheck, UserRound, type LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { NavLink, Outlet } from 'react-router';
import { cn } from '@/lib/cn';

const SECTIONS: { path: string; icon: LucideIcon }[] = [
  { path: 'profile', icon: UserRound },
  { path: 'security', icon: ShieldCheck },
  { path: 'preferences', icon: Palette },
  { path: 'notifications', icon: Bell },
  { path: 'data', icon: Database },
];

/**
 * /settings (spec 5.4): a section list on the left (a scrolling pill row on
 * phones) and the chosen section on the right. One URL per section.
 */
export function SettingsLayout() {
  const { t } = useTranslation('settings');

  return (
    <div className="mx-auto flex w-full max-w-5xl flex-col gap-6">
      <header className="flex flex-col gap-1">
        <h1 className="text-2xl font-semibold tracking-tight">{t('title')}</h1>
        <p className="text-sm text-muted">{t('description')}</p>
      </header>

      <div className="flex flex-col gap-6 lg:flex-row lg:items-start lg:gap-10">
        <nav
          aria-label={t('sections_label')}
          className="-mx-4 overflow-x-auto px-4 lg:sticky lg:top-20 lg:mx-0 lg:w-52 lg:shrink-0 lg:overflow-visible lg:px-0"
        >
          <ul className="flex gap-1 lg:flex-col">
            {SECTIONS.map(({ path, icon: Icon }) => (
              <li key={path}>
                <NavLink
                  to={path}
                  className={({ isActive }) =>
                    cn(
                      'anim-host flex h-9 items-center gap-2.5 rounded-lg px-3 text-sm whitespace-nowrap transition-colors pointer-coarse:h-11',
                      isActive
                        ? 'bg-surface-2 font-medium text-fg'
                        : 'text-muted hover:bg-surface hover:text-fg',
                    )
                  }
                >
                  <Icon aria-hidden="true" className="icon-redraw size-4 shrink-0" />
                  {t(`sections.${path}`)}
                </NavLink>
              </li>
            ))}
          </ul>
        </nav>

        <div className="flex min-w-0 flex-1 flex-col gap-6">
          <Outlet />
        </div>
      </div>
    </div>
  );
}
