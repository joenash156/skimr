import { useTranslation } from 'react-i18next';
import { Switch } from '@/components/ui/Switch';
import { useAuth } from '@/lib/auth/useAuth';
import { useUpdateMe } from '@/lib/auth/useUpdateMe';
import { toastError } from '@/lib/toast';
import { SettingsSection } from './SettingsSection';

/** The emails a user can switch off (spec 15.2); the weekly digest was cut. */
const KEYS = ['processing_done', 'report_ready', 'project_invite'] as const;

/** Settings > Notifications: email switches that save as they change. */
export function NotificationsPage() {
  const { t } = useTranslation('settings');
  const { user } = useAuth();
  const updateMe = useUpdateMe();
  if (!user) return null;

  return (
    <SettingsSection title={t('notifications.title')} description={t('notifications.hint')}>
      <ul className="divide-y divide-border">
        {KEYS.map((key) => (
          <li key={key} className="py-4 first:pt-0 last:pb-0">
            <Switch
              label={t(`notifications.${key}`)}
              description={t(`notifications.${key}_hint`)}
              checked={user.notification_prefs[key] ?? true}
              onCheckedChange={(checked) =>
                updateMe.mutate(
                  { notification_prefs: { ...user.notification_prefs, [key]: checked } },
                  { onError: (error) => toastError(error, t) },
                )
              }
            />
          </li>
        ))}
      </ul>
      <p className="rounded-lg bg-surface px-3 py-2.5 text-xs text-muted">
        {t('notifications.security_note')}
      </p>
    </SettingsSection>
  );
}
