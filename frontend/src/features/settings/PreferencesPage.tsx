import { useTranslation } from 'react-i18next';
import { Select } from '@/components/ui/Select';
import { LanguageSwitcher } from '@/app/layout/LanguageSwitcher';
import { ThemeSwitcher } from '@/app/layout/ThemeSwitcher';
import { useAuth } from '@/lib/auth/useAuth';
import { useUpdateMe } from '@/lib/auth/useUpdateMe';
import { toast, toastError } from '@/lib/toast';
import { SettingsSection } from './SettingsSection';

const STYLES = ['apa7', 'mla9', 'harvard'] as const;

/** Settings > Preferences: language, theme and citation style; each saves at once. */
export function PreferencesPage() {
  const { t } = useTranslation(['settings', 'export']);
  const { user } = useAuth();
  const updateMe = useUpdateMe();
  if (!user) return null;

  return (
    <>
      <SettingsSection
        title={t('preferences.language')}
        description={t('preferences.language_hint')}
      >
        <LanguageSwitcher variant="list" className="max-w-xs" />
      </SettingsSection>
      <SettingsSection title={t('preferences.theme')} description={t('preferences.theme_hint')}>
        <ThemeSwitcher showLegend className="max-w-sm" />
      </SettingsSection>
      <SettingsSection
        title={t('preferences.citation')}
        description={t('preferences.citation_hint')}
      >
        <Select
          className="max-w-xs"
          label={t('preferences.citation')}
          value={user.citation_style}
          disabled={updateMe.isPending}
          onChange={(event) =>
            updateMe.mutate(
              { citation_style: event.target.value as (typeof STYLES)[number] },
              {
                onSuccess: () => toast({ title: t('saved'), tone: 'success' }),
                onError: (error) => toastError(error, t),
              },
            )
          }
          options={STYLES.map((value) => ({ value, label: t(`export:style.${value}`) }))}
        />
      </SettingsSection>
    </>
  );
}
