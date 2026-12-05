import { useQueryClient } from '@tanstack/react-query';
import { Camera, Trash2 } from 'lucide-react';
import { useRef, useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Avatar } from '@/components/ui/Avatar';
import { Button } from '@/components/ui/Button';
import { Input } from '@/components/ui/Input';
import { PhoneInput } from '@/components/ui/PhoneInput';
import { normalizeError } from '@/lib/api/errors';
import { ME_QUERY_KEY, type Me } from '@/lib/auth/me';
import { useAuth } from '@/lib/auth/useAuth';
import { useUpdateMe } from '@/lib/auth/useUpdateMe';
import { toast, toastError } from '@/lib/toast';
import { deleteAvatar, uploadAvatar } from './api';
import { SettingsSection } from './SettingsSection';

const FIELDS = [
  'first_name',
  'last_name',
  'other_names',
  'institution',
  'discipline',
  'phone',
  'alt_phone',
] as const;
type Field = (typeof FIELDS)[number];
type Values = Record<Field, string>;

const valuesOf = (user: Me): Values => ({
  first_name: user.first_name,
  last_name: user.last_name,
  other_names: user.other_names ?? '',
  institution: user.institution ?? '',
  discipline: user.discipline ?? '',
  phone: user.phone ?? '',
  alt_phone: user.alt_phone ?? '',
});

/** Settings > Profile: photo, name and contact details. */
export function ProfilePage() {
  const { user } = useAuth();
  if (!user) return null;

  return (
    <>
      <PhotoSection user={user} />
      <DetailsForm key={user.id} user={user} />
    </>
  );
}

function PhotoSection({ user }: { user: Me }) {
  const { t } = useTranslation(['settings', 'common']);
  const client = useQueryClient();
  const input = useRef<HTMLInputElement>(null);
  const [busy, setBusy] = useState<'upload' | 'remove' | null>(null);
  const name = `${user.first_name} ${user.last_name}`;

  const run = async (kind: 'upload' | 'remove', action: () => Promise<Me>) => {
    setBusy(kind);
    try {
      client.setQueryData(ME_QUERY_KEY, await action());
      toast({
        title: t(kind === 'upload' ? 'profile.photo_saved' : 'profile.photo_removed'),
        tone: 'success',
      });
    } catch (error) {
      toastError(error, t);
    } finally {
      setBusy(null);
    }
  };

  return (
    <SettingsSection title={t('profile.photo')} description={t('profile.photo_hint')}>
      <div className="flex flex-wrap items-center gap-5">
        <Avatar
          name={name}
          src={user.avatar_url}
          size="lg"
          className="ring-1 ring-border ring-offset-2 ring-offset-bg"
        />
        <div className="flex flex-wrap gap-2">
          <input
            ref={input}
            type="file"
            accept="image/jpeg,image/png,image/webp"
            className="sr-only"
            tabIndex={-1}
            aria-hidden="true"
            onChange={(event) => {
              const file = event.target.files?.[0];
              event.target.value = '';
              if (file) void run('upload', () => uploadAvatar(file));
            }}
          />
          <Button
            variant="secondary"
            size="sm"
            loading={busy === 'upload'}
            disabled={busy !== null}
            onClick={() => input.current?.click()}
          >
            <Camera aria-hidden="true" className="size-4" />
            {user.avatar_url ? t('profile.change_photo') : t('profile.upload_photo')}
          </Button>
          {user.avatar_url && (
            <Button
              variant="ghost"
              size="sm"
              loading={busy === 'remove'}
              disabled={busy !== null}
              onClick={() => void run('remove', deleteAvatar)}
            >
              <Trash2 aria-hidden="true" className="size-4" />
              {t('profile.remove_photo')}
            </Button>
          )}
        </div>
      </div>
    </SettingsSection>
  );
}

function DetailsForm({ user }: { user: Me }) {
  const { t } = useTranslation(['settings', 'common']);
  const updateMe = useUpdateMe();
  const [saved, setSaved] = useState<Values>(() => valuesOf(user));
  const [values, setValues] = useState<Values>(saved);
  const [errors, setErrors] = useState<Partial<Record<Field, string>>>({});
  const dirty = FIELDS.some((field) => values[field].trim() !== saved[field].trim());
  const set = (field: Field) => (value: string) => {
    setValues((current) => ({ ...current, [field]: value }));
    setErrors((current) => ({ ...current, [field]: undefined }));
  };

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    const missing: Partial<Record<Field, string>> = {};
    for (const field of ['first_name', 'last_name'] as const) {
      if (values[field].trim() === '') missing[field] = t('common:validation.required');
    }
    if (Object.keys(missing).length > 0) {
      setErrors(missing);
      return;
    }
    const changed: Record<string, string | null> = {};
    for (const field of FIELDS) {
      const value = values[field].trim();
      if (value !== saved[field].trim()) changed[field] = value === '' ? null : value;
    }
    try {
      const me = await updateMe.mutateAsync(changed);
      const fresh = valuesOf(me);
      setSaved(fresh);
      setValues(fresh);
      toast({ title: t('saved'), tone: 'success' });
    } catch (error) {
      const fields = normalizeError(error).fields ?? {};
      const mapped: Partial<Record<Field, string>> = {};
      for (const field of FIELDS) {
        if (fields[field]) mapped[field] = fields[field];
      }
      if (Object.keys(mapped).length > 0) setErrors(mapped);
      else toastError(error, t);
    }
  };

  return (
    <form onSubmit={(event) => void submit(event)} noValidate>
      <SettingsSection
        title={t('profile.details')}
        description={t('profile.details_hint')}
        footer={
          <>
            {dirty && (
              <Button
                variant="ghost"
                onClick={() => {
                  setValues(saved);
                  setErrors({});
                }}
              >
                {t('cancel')}
              </Button>
            )}
            <Button type="submit" loading={updateMe.isPending} disabled={!dirty}>
              {t('save')}
            </Button>
          </>
        }
      >
        <div className="grid gap-4 sm:grid-cols-2">
          <Input
            label={t('profile.first_name')}
            autoComplete="given-name"
            required
            value={values.first_name}
            onChange={(e) => set('first_name')(e.target.value)}
            error={errors.first_name}
          />
          <Input
            label={t('profile.last_name')}
            autoComplete="family-name"
            required
            value={values.last_name}
            onChange={(e) => set('last_name')(e.target.value)}
            error={errors.last_name}
          />
          <Input
            className="sm:col-span-2"
            label={t('profile.other_names')}
            hint={t('optional')}
            autoComplete="additional-name"
            value={values.other_names}
            onChange={(e) => set('other_names')(e.target.value)}
            error={errors.other_names}
          />
          <Input
            label={t('profile.institution')}
            hint={t('optional')}
            autoComplete="organization"
            value={values.institution}
            onChange={(e) => set('institution')(e.target.value)}
            error={errors.institution}
          />
          <Input
            label={t('profile.discipline')}
            hint={t('optional')}
            value={values.discipline}
            onChange={(e) => set('discipline')(e.target.value)}
            error={errors.discipline}
          />
          <PhoneInput
            label={t('profile.phone')}
            hint={t('optional')}
            name="phone"
            value={values.phone}
            onChange={set('phone')}
            error={errors.phone}
          />
          <PhoneInput
            label={t('profile.alt_phone')}
            hint={t('optional')}
            name="alt_phone"
            value={values.alt_phone}
            onChange={set('alt_phone')}
            error={errors.alt_phone}
          />
        </div>
        <p className="text-sm text-muted">
          {t('profile.email_note', { email: user.email })}{' '}
          <Link
            to="/settings/security"
            className="font-medium text-fg underline-offset-4 hover:underline"
          >
            {t('profile.email_change')}
          </Link>
        </p>
      </SettingsSection>
    </form>
  );
}
