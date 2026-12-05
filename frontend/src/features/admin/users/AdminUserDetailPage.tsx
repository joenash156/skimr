import { ArrowLeft } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useParams } from 'react-router';
import { Alert } from '@/components/ui/Alert';
import { Badge } from '@/components/ui/Badge';
import { Button } from '@/components/ui/Button';
import { Card } from '@/components/ui/Card';
import { ConfirmDialog } from '@/components/ui/ConfirmDialog';
import { Skeleton } from '@/components/ui/Skeleton';
import { errorMessage, normalizeError } from '@/lib/api/errors';
import { useAuth } from '@/lib/auth/useAuth';
import { formatBytes } from '@/lib/format';
import { DEFAULT_LANGUAGE, isSupportedLanguage } from '@/lib/i18n';
import { toast, toastError } from '@/lib/toast';
import { useAdminUser, useUserAction } from '../queries';
import { getAvailableAdminUserActions, type AdminUserAction } from './adminUsersMock';
import { toAdminUserDetailViewModel } from './adminUsersPresentation';
import { STATUS_TONE } from './AdminUsersPage';

const ACTION_LABEL: Record<AdminUserAction, string> = {
  suspend: 'users.actions.suspend',
  reactivate: 'users.actions.reactivate',
  delete: 'users.actions.delete',
  reset_quota: 'users.actions.resetQuota',
  resend_verification: 'users.actions.resendVerification',
};

const DANGER: readonly AdminUserAction[] = ['suspend', 'delete'];

/** /admin/users/:userId (spec 5.4, F12): profile, usage, actions with a reason, activity. */
export function AdminUserDetailPage() {
  const { userId = '' } = useParams();
  const { t, i18n } = useTranslation('admin');
  const { user: me } = useAuth();
  const locale = isSupportedLanguage(i18n.language) ? i18n.language : DEFAULT_LANGUAGE;
  const query = useAdminUser(userId);
  const act = useUserAction(userId);
  const [pending, setPending] = useState<AdminUserAction | null>(null);

  const back = (
    <Link
      to=".."
      relative="path"
      className="flex items-center gap-1 text-sm text-muted hover:text-fg"
    >
      <ArrowLeft aria-hidden="true" className="size-4" />
      {t('users.title')}
    </Link>
  );

  if (query.isPending) {
    return (
      <div className="flex flex-col gap-4">
        {back}
        <Skeleton className="h-40 w-full" />
      </div>
    );
  }
  if (query.isError) {
    return (
      <div className="flex flex-col gap-4">
        {back}
        <Alert tone="danger">
          {normalizeError(query.error).status === 404
            ? t('users.detail.notFound')
            : errorMessage(query.error, t)}
        </Alert>
      </div>
    );
  }

  const user = query.data;
  const view = toAdminUserDetailViewModel(user, locale);
  const actions = me ? getAvailableAdminUserActions(me.role, user) : [];
  const notProvided = t('users.detail.notProvided');

  async function confirm(reason: string) {
    if (!pending) return;
    try {
      await act.mutateAsync({ action: pending, reason });
      toast({ tone: 'success', title: t('users.actions.completed') });
    } catch (error) {
      toastError(error, t);
    }
  }

  return (
    <div className="flex flex-col gap-4">
      {back}
      <div className="flex flex-wrap items-center gap-3">
        <h2 className="text-xl font-semibold">{view.user.displayName}</h2>
        <Badge tone={STATUS_TONE[user.status]}>{t(view.user.statusTranslationKey)}</Badge>
        <Badge>{t(view.user.roleTranslationKey)}</Badge>
      </div>

      <div className="grid gap-4 lg:grid-cols-3">
        <Card className="flex flex-col gap-3 lg:col-span-2">
          <h3 className="text-sm font-semibold">{t('users.detail.profile')}</h3>
          <dl className="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
            <Item label={t('users.table.email')} value={view.user.email} />
            <Item
              label={t('users.table.verified')}
              value={t(view.user.verificationTranslationKey)}
            />
            <Item label={t('users.detail.phone')} value={view.phone ?? notProvided} />
            <Item label={t('users.detail.institution')} value={view.institution ?? notProvided} />
            <Item label={t('users.detail.discipline')} value={view.discipline ?? notProvided} />
            <Item label={t('users.detail.signedUp')} value={view.user.createdAt ?? ''} />
            <Item
              label={t('users.table.lastLogin')}
              value={view.user.lastLoginAt ?? t('users.table.noLastLogin')}
            />
            <Item
              label={`${t('users.table.projects')} / ${t('users.table.sources')}`}
              value={`${view.user.projectCount} / ${view.user.sourceCount}`}
            />
          </dl>
        </Card>

        <Card className="flex flex-col gap-3">
          <h3 className="text-sm font-semibold">{t('users.detail.usage')}</h3>
          <dl className="flex flex-col gap-2 text-sm">
            <Item
              label={t('users.detail.aiCallsToday')}
              value={t('users.detail.ofLimit', {
                count: user.usage.aiCallsToday,
                limit: user.usage.aiCallsLimit,
              })}
            />
            <Item label={t('users.detail.aiCallsThisMonth')} value={view.aiCallsThisMonth} />
            <Item
              label={t('users.detail.storage')}
              value={`${formatBytes(user.usage.storageBytes, locale)} / ${formatBytes(user.usage.storageLimitBytes, locale)}`}
            />
          </dl>
        </Card>
      </div>

      <Card className="flex flex-col gap-3">
        <h3 className="text-sm font-semibold">{t('users.actions.title')}</h3>
        {actions.length === 0 ? (
          <p className="text-sm text-muted">{t('users.actions.none')}</p>
        ) : (
          <div className="flex flex-wrap gap-2">
            {actions.map((action) => (
              <Button
                key={action}
                variant={DANGER.includes(action) ? 'danger' : 'secondary'}
                size="sm"
                onClick={() => setPending(action)}
              >
                {t(ACTION_LABEL[action])}
              </Button>
            ))}
          </div>
        )}
      </Card>

      <Card className="flex flex-col gap-3">
        <h3 className="text-sm font-semibold">{t('users.detail.activity')}</h3>
        <ol className="flex flex-col divide-y divide-border text-sm">
          {view.activity.map((entry) => (
            <li key={entry.id} className="flex flex-col gap-0.5 py-2">
              <div className="flex flex-wrap items-baseline justify-between gap-2">
                <span className="font-medium">{t(entry.typeTranslationKey)}</span>
                <span className="text-xs text-muted">{entry.createdAt}</span>
              </div>
              <span className="text-xs text-muted">{t(entry.actorRoleTranslationKey)}</span>
              {entry.reason && <p className="text-muted">“{entry.reason}”</p>}
            </li>
          ))}
        </ol>
      </Card>

      <ConfirmDialog
        open={pending !== null}
        onOpenChange={(open) => {
          if (!open) setPending(null);
        }}
        title={pending ? t(ACTION_LABEL[pending]) : ''}
        description={pending ? t(`users.actions.confirm.${pending}`, { email: user.email }) : ''}
        confirmLabel={pending ? t(ACTION_LABEL[pending]) : ''}
        tone={pending && DANGER.includes(pending) ? 'danger' : 'default'}
        reason={{
          label: t('users.actions.reasonLabel'),
          required: true,
          hint: t('users.actions.reasonHint'),
        }}
        onConfirm={confirm}
      />
    </div>
  );
}

function Item({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex flex-col">
      <dt className="text-xs text-muted">{label}</dt>
      <dd className="break-words">{value}</dd>
    </div>
  );
}
