import { Download, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { PasswordInput } from '@/components/ui/PasswordInput';
import { errorMessage } from '@/lib/api/errors';
import { useAuth } from '@/lib/auth/useAuth';
import { toast, toastError } from '@/lib/toast';
import { deleteAccount, downloadMyData } from './api';
import { SettingsSection } from './SettingsSection';

/** Settings > Data: take everything with you, or delete the account. */
export function DataPage() {
  const { t } = useTranslation(['settings', 'common']);
  const { user, clearSession } = useAuth();
  const navigate = useNavigate();
  const [downloading, setDownloading] = useState(false);
  const [open, setOpen] = useState(false);
  const [password, setPassword] = useState('');
  const [error, setError] = useState<string | undefined>();
  const [deleting, setDeleting] = useState(false);
  if (!user) return null;

  const download = async () => {
    setDownloading(true);
    try {
      const name = await downloadMyData();
      toast({ title: t('data.downloaded', { name }), tone: 'success' });
    } catch (err) {
      toastError(err, t);
    } finally {
      setDownloading(false);
    }
  };

  const remove = async () => {
    if (password === '') return setError(t('common:validation.required'));
    setDeleting(true);
    try {
      await deleteAccount(password);
      clearSession();
      void navigate('/login', { replace: true });
    } catch (err) {
      setError(errorMessage(err, t));
      setDeleting(false);
    }
  };

  return (
    <>
      <SettingsSection
        title={t('data.export')}
        description={t('data.export_hint')}
        footer={
          <Button variant="secondary" loading={downloading} onClick={() => void download()}>
            <Download aria-hidden="true" className="size-4" />
            {t('data.export_button')}
          </Button>
        }
      >
        <ul className="grid gap-2 text-sm text-muted sm:grid-cols-2">
          {(['profile', 'projects', 'sources', 'results'] as const).map((item) => (
            <li key={item} className="flex items-center gap-2">
              <span aria-hidden="true" className="size-1.5 rounded-full bg-primary" />
              {t(`data.includes.${item}`)}
            </li>
          ))}
        </ul>
      </SettingsSection>

      <SettingsSection
        tone="danger"
        title={t('data.delete')}
        description={t('data.delete_hint')}
        footer={
          <Button
            variant="danger"
            onClick={() => {
              setOpen(true);
              setPassword('');
              setError(undefined);
            }}
            disabled={!user.has_password}
          >
            <Trash2 aria-hidden="true" className="size-4" />
            {t('data.delete_button')}
          </Button>
        }
      >
        {!user.has_password && <p className="text-sm text-muted">{t('data.delete_google')}</p>}
      </SettingsSection>

      <Dialog
        open={open}
        onOpenChange={(next) => !deleting && setOpen(next)}
        dismissible={!deleting}
        title={t('data.confirm_title')}
        description={t('data.confirm_body')}
        footer={
          <>
            <Button variant="ghost" onClick={() => setOpen(false)} disabled={deleting}>
              {t('cancel')}
            </Button>
            <Button variant="danger" loading={deleting} onClick={() => void remove()}>
              {t('data.confirm_button')}
            </Button>
          </>
        }
      >
        <PasswordInput
          label={t('security.current_password')}
          autoComplete="current-password"
          value={password}
          onChange={(event) => {
            setPassword(event.target.value);
            setError(undefined);
          }}
          error={error}
        />
      </Dialog>
    </>
  );
}
