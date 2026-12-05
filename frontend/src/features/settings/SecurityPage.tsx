import { KeyRound, Mail } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { Alert } from '@/components/ui/Alert';
import { Badge } from '@/components/ui/Badge';
import { Button } from '@/components/ui/Button';
import { Input } from '@/components/ui/Input';
import { PasswordInput } from '@/components/ui/PasswordInput';
import { errorMessage, normalizeError } from '@/lib/api/errors';
import { useAuth } from '@/lib/auth/useAuth';
import { toast } from '@/lib/toast';
import { changeEmail, changePassword } from './api';
import { SettingsSection } from './SettingsSection';

type Errors = Record<string, string | undefined>;

/** Settings > Security: sign-in methods, email and password. */
export function SecurityPage() {
  const { user } = useAuth();
  if (!user) return null;

  return (
    <>
      <SignInMethods
        hasPassword={user.has_password ?? false}
        google={user.google_linked ?? false}
      />
      <EmailForm current={user.email} hasPassword={user.has_password ?? false} />
      {user.has_password && <PasswordForm />}
    </>
  );
}

function SignInMethods({ hasPassword, google }: { hasPassword: boolean; google: boolean }) {
  const { t } = useTranslation('settings');
  const row = (icon: typeof Mail, label: string, on: boolean) => {
    const Icon = icon;
    return (
      <li className="flex items-center justify-between gap-3 py-3 first:pt-0 last:pb-0">
        <span className="flex items-center gap-3 text-sm">
          <span className="flex size-8 items-center justify-center rounded-lg bg-surface-2">
            <Icon aria-hidden="true" className="size-4 text-muted" />
          </span>
          {label}
        </span>
        <Badge tone={on ? 'success' : 'neutral'}>{on ? t('security.on') : t('security.off')}</Badge>
      </li>
    );
  };

  return (
    <SettingsSection title={t('security.methods')} description={t('security.methods_hint')}>
      <ul className="divide-y divide-border">
        {row(KeyRound, t('security.password_method'), hasPassword)}
        {row(Mail, t('security.google_method'), google)}
      </ul>
      {!hasPassword && <p className="text-sm text-muted">{t('security.no_password')}</p>}
    </SettingsSection>
  );
}

function EmailForm({ current, hasPassword }: { current: string; hasPassword: boolean }) {
  const { t } = useTranslation(['settings', 'common']);
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [errors, setErrors] = useState<Errors>({});
  const [busy, setBusy] = useState(false);
  const [sent, setSent] = useState<string | null>(null);

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    const next: Errors = {
      email: /^\S+@\S+\.\S+$/.test(email.trim()) ? undefined : t('common:validation.email'),
      password: password === '' ? t('common:validation.required') : undefined,
    };
    if (next.email || next.password) return setErrors(next);
    setBusy(true);
    try {
      setSent(await changeEmail({ email: email.trim(), password }));
      setEmail('');
      setPassword('');
      setErrors({});
    } catch (error) {
      const fields = normalizeError(error).fields ?? {};
      if (fields.email || fields.password)
        setErrors({ email: fields.email, password: fields.password });
      else setErrors({ password: errorMessage(error, t) });
    } finally {
      setBusy(false);
    }
  };

  return (
    <form onSubmit={(event) => void submit(event)} noValidate>
      <SettingsSection
        title={t('security.email')}
        description={t('security.email_hint', { email: current })}
        footer={
          hasPassword && (
            <Button type="submit" loading={busy}>
              {t('security.email_submit')}
            </Button>
          )
        }
      >
        {sent && <Alert tone="success">{sent}</Alert>}
        {hasPassword ? (
          <div className="grid gap-4 sm:grid-cols-2">
            <Input
              label={t('security.new_email')}
              type="email"
              autoComplete="email"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              error={errors.email}
            />
            <PasswordInput
              label={t('security.current_password')}
              autoComplete="current-password"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              error={errors.password}
            />
          </div>
        ) : (
          <p className="text-sm text-muted">{t('security.email_google')}</p>
        )}
      </SettingsSection>
    </form>
  );
}

function PasswordForm() {
  const { t } = useTranslation(['settings', 'common']);
  const { clearSession } = useAuth();
  const navigate = useNavigate();
  const [values, setValues] = useState({
    current_password: '',
    password: '',
    password_confirmation: '',
  });
  const [errors, setErrors] = useState<Errors>({});
  const [busy, setBusy] = useState(false);
  const set = (field: keyof typeof values) => (value: string) => {
    setValues((v) => ({ ...v, [field]: value }));
    setErrors((e) => ({ ...e, [field]: undefined }));
  };

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    const next: Errors = {
      current_password:
        values.current_password === '' ? t('common:validation.required') : undefined,
      password: values.password.length < 10 ? t('common:validation.password_too_short') : undefined,
      password_confirmation:
        values.password !== values.password_confirmation
          ? t('common:validation.password_mismatch')
          : undefined,
    };
    if (Object.values(next).some(Boolean)) return setErrors(next);
    setBusy(true);
    try {
      await changePassword(values);
      // Every session ended, this one too (spec 11): sign in again with the new password.
      clearSession();
      toast({ title: t('security.password_changed'), tone: 'success' });
      void navigate('/login', { replace: true });
    } catch (error) {
      const fields = normalizeError(error).fields ?? {};
      if (Object.keys(fields).length > 0) setErrors(fields);
      else setErrors({ current_password: errorMessage(error, t) });
      setBusy(false);
    }
  };

  return (
    <form onSubmit={(event) => void submit(event)} noValidate>
      <SettingsSection
        title={t('security.password')}
        description={t('security.password_hint')}
        footer={
          <Button type="submit" loading={busy}>
            {t('security.password_submit')}
          </Button>
        }
      >
        <div className="grid gap-4 sm:grid-cols-2">
          <PasswordInput
            className="sm:col-span-2"
            label={t('security.current_password')}
            autoComplete="current-password"
            value={values.current_password}
            onChange={(e) => set('current_password')(e.target.value)}
            error={errors.current_password}
          />
          <PasswordInput
            label={t('security.new_password')}
            autoComplete="new-password"
            strengthOf={values.password}
            value={values.password}
            onChange={(e) => set('password')(e.target.value)}
            error={errors.password}
          />
          <PasswordInput
            label={t('security.confirm_password')}
            autoComplete="new-password"
            value={values.password_confirmation}
            onChange={(e) => set('password_confirmation')(e.target.value)}
            error={errors.password_confirmation}
          />
        </div>
      </SettingsSection>
    </form>
  );
}
