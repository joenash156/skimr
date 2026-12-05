import { MailOpen } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Card } from '@/components/ui/Card';
import { errorMessage, normalizeError } from '@/lib/api/errors';
import { useAuth } from '@/lib/auth/useAuth';
import { toast } from '@/lib/toast';
import { useAcceptInvite } from './queries';

/**
 * The page a project invitation email opens (F18). It is signed-in only, so a
 * signed-out invitee logs in or signs up first and comes straight back here.
 */
export function AcceptInvitationPage() {
  const { t } = useTranslation(['sharing', 'common']);
  const [params] = useSearchParams();
  const navigate = useNavigate();
  const { user } = useAuth();
  const accept = useAcceptInvite();
  const token = params.get('token') ?? '';
  const wrongAccount = accept.isError && normalizeError(accept.error).code === 'FORBIDDEN';

  const onAccept = async () => {
    try {
      const project = await accept.mutateAsync(token);
      toast({ tone: 'success', title: t('accept.done', { title: project.title }) });
      void navigate(`/projects/${project.id}`, { replace: true });
    } catch {
      // Shown below.
    }
  };

  return (
    <div className="mx-auto flex w-full max-w-lg flex-col gap-6 py-6">
      <Card className="flex flex-col gap-4">
        <div className="flex items-start gap-3">
          <MailOpen aria-hidden="true" className="mt-0.5 size-6 shrink-0 text-primary" />
          <div>
            <h1 className="text-xl font-semibold">{t('accept.title')}</h1>
            <p className="text-sm text-muted">{t('accept.body', { email: user?.email ?? '' })}</p>
          </div>
        </div>

        {token === '' ? (
          <Alert tone="danger">{t('accept.no_token')}</Alert>
        ) : (
          accept.isError && <Alert tone="danger">{errorMessage(accept.error, t)}</Alert>
        )}

        <div className="flex flex-wrap gap-2">
          {wrongAccount ? (
            <Button onClick={() => void navigate('/logout')}>{t('accept.switch_account')}</Button>
          ) : (
            <Button
              onClick={() => void onAccept()}
              loading={accept.isPending}
              disabled={token === '' || accept.isError}
            >
              {t('accept.action')}
            </Button>
          )}
          <Link
            to="/"
            className="inline-flex items-center px-3 text-sm font-medium text-muted hover:text-fg"
          >
            {t('accept.not_now')}
          </Link>
        </div>
      </Card>
    </div>
  );
}
