import { useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Card } from '@/components/ui/Card';
import { Input } from '@/components/ui/Input';
import { Skeleton } from '@/components/ui/Skeleton';
import { Switch } from '@/components/ui/Switch';
import { Textarea } from '@/components/ui/Textarea';
import { errorMessage, normalizeError } from '@/lib/api/errors';
import { formatDate, formatTime } from '@/lib/format';
import { toast, toastError } from '@/lib/toast';
import type { AdminSettings, AdminSettingsUpdate } from '../api';
import { useAdminSettings, useUpdateSettings } from '../queries';

type Features = AdminSettings['features'];
type Quotas = AdminSettings['quotas'];

const FLAGS: (keyof Features)[] = ['add_link', 'paste_text', 'discover', 'upload_images', 'chat'];
const QUOTAS: { key: keyof Quotas; min: number; max: number }[] = [
  { key: 'ai_requests_per_day', min: 1, max: 10000 },
  { key: 'links_per_day', min: 1, max: 10000 },
  { key: 'ocr_pages_per_day', min: 0, max: 10000 },
  { key: 'sources_per_project', min: 1, max: 1000 },
  { key: 'sources_per_user', min: 1, max: 10000 },
  { key: 'storage_mb', min: 1, max: 100000 },
];

/** /admin/settings (spec 5.4, F12): maintenance mode, feature flags and quota defaults. */
export function AdminSettingsPage() {
  const { t } = useTranslation('admin');
  const settings = useAdminSettings();

  return (
    <section className="flex flex-col gap-4" aria-labelledby="admin-settings-title">
      <div className="flex flex-col gap-1">
        <h2 id="admin-settings-title" className="text-lg font-semibold">
          {t('settings.title')}
        </h2>
        <p className="text-sm text-muted">{t('settings.description')}</p>
      </div>
      {settings.isPending ? (
        <Skeleton className="h-96 w-full" />
      ) : settings.isError ? (
        <Alert tone="danger">{errorMessage(settings.error, t)}</Alert>
      ) : (
        // Re-mount after a save so the form starts from what the server stored.
        <SettingsForm key={settings.data.updated_at ?? 'defaults'} saved={settings.data} />
      )}
    </section>
  );
}

function SettingsForm({ saved }: { saved: AdminSettings }) {
  const { t, i18n } = useTranslation('admin');
  const update = useUpdateSettings();
  const [enabled, setEnabled] = useState(saved.maintenance.enabled);
  const [message, setMessage] = useState(saved.maintenance.message ?? '');
  const [features, setFeatures] = useState<Features>(saved.features);
  const [quotas, setQuotas] = useState<Record<keyof Quotas, string>>(
    () =>
      Object.fromEntries(QUOTAS.map(({ key }) => [key, String(saved.quotas[key])])) as Record<
        keyof Quotas,
        string
      >,
  );
  const [reason, setReason] = useState('');
  const [errors, setErrors] = useState<Record<string, string>>({});

  function changes(): AdminSettingsUpdate | null {
    const body: AdminSettingsUpdate = {};
    const trimmed = message.trim() === '' ? null : message.trim();
    if (enabled !== saved.maintenance.enabled || trimmed !== saved.maintenance.message) {
      body.maintenance = { enabled, message: trimmed };
    }
    const flagChanges = Object.fromEntries(
      FLAGS.filter((flag) => features[flag] !== saved.features[flag]).map((flag) => [
        flag,
        features[flag],
      ]),
    );
    if (Object.keys(flagChanges).length > 0) body.features = flagChanges;
    const quotaChanges: Record<string, number> = {};
    for (const { key } of QUOTAS) {
      const value = Number(quotas[key]);
      if (value !== saved.quotas[key]) quotaChanges[key] = value;
    }
    if (Object.keys(quotaChanges).length > 0) body.quotas = quotaChanges;
    if (!body.maintenance && !body.features && !body.quotas) return null;
    if (reason.trim() !== '') body.reason = reason.trim();
    return body;
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    const invalid: Record<string, string> = {};
    for (const { key, min, max } of QUOTAS) {
      const value = Number(quotas[key]);
      if (quotas[key].trim() === '' || !Number.isInteger(value) || value < min || value > max) {
        invalid[`quotas.${key}`] = t('settings.quotas.range', { min, max });
      }
    }
    setErrors(invalid);
    if (Object.keys(invalid).length > 0) return;
    const body = changes();
    if (!body) {
      toast({ title: t('settings.no_changes') });
      return;
    }
    try {
      await update.mutateAsync(body);
      toast({ tone: 'success', title: t('settings.saved') });
    } catch (error) {
      const apiError = normalizeError(error);
      if (Object.keys(apiError.fields).length > 0) setErrors(apiError.fields);
      toastError(apiError, t);
    }
  }

  return (
    <form onSubmit={submit} noValidate className="flex flex-col gap-4">
      <Card className="flex flex-col gap-3">
        <h3 className="text-sm font-semibold">{t('settings.maintenance.title')}</h3>
        <Switch
          label={t('settings.maintenance.enabled')}
          description={t('settings.maintenance.enabled_hint')}
          checked={enabled}
          onCheckedChange={setEnabled}
        />
        {enabled && !saved.maintenance.enabled && (
          <Alert tone="warning">{t('settings.maintenance.warning')}</Alert>
        )}
        <Textarea
          label={t('settings.maintenance.message')}
          hint={t('settings.maintenance.message_hint')}
          value={message}
          onChange={(event) => setMessage(event.target.value)}
          maxLength={300}
          rows={2}
          error={errors['maintenance.message']}
        />
      </Card>

      <Card className="flex flex-col gap-3">
        <h3 className="text-sm font-semibold">{t('settings.features.title')}</h3>
        {FLAGS.map((flag) => (
          <Switch
            key={flag}
            label={t(`settings.features.${flag}`)}
            description={t(`settings.features.${flag}_hint`)}
            checked={features[flag]}
            onCheckedChange={(checked) =>
              setFeatures((current) => ({ ...current, [flag]: checked }))
            }
          />
        ))}
      </Card>

      <Card className="flex flex-col gap-3">
        <h3 className="text-sm font-semibold">{t('settings.quotas.title')}</h3>
        <p className="text-sm text-muted">{t('settings.quotas.hint')}</p>
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
          {QUOTAS.map(({ key, min, max }) => (
            <Input
              key={key}
              label={t(`settings.quotas.${key}`)}
              type="number"
              inputMode="numeric"
              min={min}
              max={max}
              step={1}
              value={quotas[key]}
              onChange={(event) =>
                setQuotas((current) => ({ ...current, [key]: event.target.value }))
              }
              error={errors[`quotas.${key}`]}
            />
          ))}
        </div>
      </Card>

      <Card className="flex flex-col gap-3">
        <Input
          label={t('settings.reason')}
          hint={t('settings.reason_hint')}
          value={reason}
          maxLength={500}
          onChange={(event) => setReason(event.target.value)}
        />
        <div className="flex flex-wrap items-center justify-between gap-3">
          <span className="text-xs text-muted">
            {saved.updated_at
              ? t('settings.updated_at', {
                  when: `${formatDate(saved.updated_at, i18n.language)} ${formatTime(saved.updated_at, i18n.language)}`,
                })
              : t('settings.defaults')}
          </span>
          <Button type="submit" loading={update.isPending}>
            {t('settings.save')}
          </Button>
        </div>
      </Card>
    </form>
  );
}
