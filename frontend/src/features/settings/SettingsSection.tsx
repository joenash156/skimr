import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';

interface SettingsSectionProps {
  title: string;
  description?: ReactNode;
  children: ReactNode;
  /** Actions, right-aligned under a hairline (Save, Download...). */
  footer?: ReactNode;
  tone?: 'default' | 'danger';
  className?: string;
}

/**
 * One settings card: a short heading and explanation, the controls, and an
 * optional footer row. Danger cards (delete account) get a red edge.
 */
export function SettingsSection({
  title,
  description,
  children,
  footer,
  tone = 'default',
  className,
}: SettingsSectionProps) {
  return (
    <section
      className={cn(
        'overflow-hidden rounded-xl border bg-bg',
        tone === 'danger' ? 'border-danger/40' : 'border-border',
        className,
      )}
    >
      <div className="flex flex-col gap-5 p-5 sm:p-6">
        <div className="flex flex-col gap-1">
          <h2 className={cn('text-base font-semibold', tone === 'danger' && 'text-danger')}>
            {title}
          </h2>
          {description && <p className="text-sm text-muted">{description}</p>}
        </div>
        {children}
      </div>
      {footer && (
        <div
          className={cn(
            'flex flex-wrap items-center justify-end gap-3 border-t px-5 py-3 sm:px-6',
            tone === 'danger' ? 'border-danger/30 bg-danger/5' : 'border-border bg-surface',
          )}
        >
          {footer}
        </div>
      )}
    </section>
  );
}
