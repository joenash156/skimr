import { ShieldCheck, UserPlus } from 'lucide-react';
import { useId, useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Alert } from '@/components/ui/Alert';
import { Badge } from '@/components/ui/Badge';
import { Button } from '@/components/ui/Button';
import { ConfirmDialog } from '@/components/ui/ConfirmDialog';
import { Dialog } from '@/components/ui/Dialog';
import { EmptyState } from '@/components/ui/EmptyState';
import { Input } from '@/components/ui/Input';
import { Skeleton } from '@/components/ui/Skeleton';
import { errorMessage, normalizeError } from '@/lib/api/errors';
import { useAuth } from '@/lib/auth/useAuth';
import { formatDate, formatTime } from '@/lib/format';
import { toast, toastError } from '@/lib/toast';
import type { AdminAccount, AdminAccountAction } from '../api';
import { useAdminAction, useAdmins, useInviteAdmin } from '../queries';
import { STATUS_TONE } from '../users/AdminUsersPage';

const DANGER: readonly AdminAccountAction[] = ['suspend', 'delete', 'demote'];

/** Which actions fit an admin's status; the API checks again (and guards the last super admin). */
export function availableAdminActions(account: AdminAccount, myId: string | undefined) {
  if (account.id === myId || account.status === 'deleted') return [];
  const actions: AdminAccountAction[] = [];
  if (account.status === 'invited') actions.push('resend');
  if (account.status === 'active') actions.push('suspend');
  if (account.status === 'suspended') actions.push('reactivate');
  if (account.status === 'active' || account.status === 'suspended') actions.push('demote');
  actions.push('delete');
  return actions;
}

/** /admin/admins (spec 4, 5.4, F12): super admins invite and manage admins. */
export function AdminsPage() {
  const { t, i18n } = useTranslation('admin');
  const { user: me } = useAuth();
  const admins = useAdmins();
  const act = useAdminAction();
  const [inviting, setInviting] = useState(false);
  // Read once: render must stay pure (react-hooks/purity).
  const [now] = useState(() => Date.now());
  const [pending, setPending] = useState<{
    account: AdminAccount;
    action: AdminAccountAction;
  } | null>(null);
  const when = (iso: string) =>
    `${formatDate(iso, i18n.language)} ${formatTime(iso, i18n.language)}`;

  async function confirm(reason: string) {
    if (!pending) return;
    try {
      await act.mutateAsync({ id: pending.account.id, action: pending.action, reason });
      toast({ tone: 'success', title: t(`admins.done.${pending.action}`) });
    } catch (error) {
      toastError(error, t);
    }
  }

  return (
    <section className="flex flex-col gap-4" aria-labelledby="admin-admins-title">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="flex flex-col gap-1">
          <h2 id="admin-admins-title" className="text-lg font-semibold">
            {t('admins.title')}
          </h2>
          <p className="text-sm text-muted">{t('admins.description')}</p>
        </div>
        <Button onClick={() => setInviting(true)}>
          <UserPlus aria-hidden="true" className="size-4" />
          {t('admins.invite.open')}
        </Button>
      </div>

      {admins.isPending ? (
        <Skeleton className="h-40 w-full" />
      ) : admins.isError ? (
        <Alert tone="danger">{errorMessage(admins.error, t)}</Alert>
      ) : admins.data.length === 0 ? (
        <EmptyState icon={ShieldCheck} title={t('admins.empty')} />
      ) : (
        <ul className="flex flex-col divide-y divide-border rounded-xl border border-border">
          {admins.data.map((account) => {
            const actions = availableAdminActions(account, me?.id);
            const expired =
              account.invite_expires_at !== null &&
              new Date(account.invite_expires_at).getTime() < now;
            return (
              <li
                key={account.id}
                className="flex flex-col gap-3 p-4 sm:flex-row sm:items-center sm:justify-between"
              >
                <div className="flex min-w-0 flex-col gap-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-medium">
                      {account.first_name} {account.last_name}
                    </span>
                    <Badge>{t(`users.role.${account.role}`)}</Badge>
                    <Badge tone={STATUS_TONE[account.status]}>
                      {t(`users.status.${account.status}`)}
                    </Badge>
                    {account.id === me?.id && <Badge tone="primary">{t('admins.you')}</Badge>}
                  </div>
                  <span className="truncate text-sm text-muted">{account.email}</span>
                  {account.invite_expires_at && (
                    <span className={expired ? 'text-xs text-danger' : 'text-xs text-muted'}>
                      {expired
                        ? t('admins.invite_expired', { when: when(account.invite_expires_at) })
                        : t('admins.invite_expires', { when: when(account.invite_expires_at) })}
                    </span>
                  )}
                </div>
                {actions.length > 0 && (
                  <div className="flex flex-wrap gap-2">
                    {actions.map((action) => (
                      <Button
                        key={action}
                        size="sm"
                        variant={DANGER.includes(action) ? 'ghost' : 'secondary'}
                        onClick={() => setPending({ account, action })}
                        aria-label={t(`admins.actions_for.${action}`, { email: account.email })}
                      >
                        {t(`admins.actions.${action}`)}
                      </Button>
                    ))}
                  </div>
                )}
              </li>
            );
          })}
        </ul>
      )}

      <InviteDialog open={inviting} onOpenChange={setInviting} />

      <ConfirmDialog
        open={pending !== null}
        onOpenChange={(open) => {
          if (!open) setPending(null);
        }}
        title={pending ? t(`admins.actions.${pending.action}`) : ''}
        description={
          pending ? t(`admins.confirm.${pending.action}`, { email: pending.account.email }) : ''
        }
        confirmLabel={pending ? t(`admins.actions.${pending.action}`) : ''}
        tone={pending && DANGER.includes(pending.action) ? 'danger' : 'default'}
        reason={{ label: t('users.actions.reasonLabel'), required: true }}
        onConfirm={confirm}
      />
    </section>
  );
}

function InviteDialog({
  open,
  onOpenChange,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
}) {
  const { t } = useTranslation('admin');
  const invite = useInviteAdmin();
  const formId = useId();
  const empty = { first_name: '', last_name: '', email: '' };
  const [values, setValues] = useState(empty);
  const [errors, setErrors] = useState<Record<string, string>>({});

  function close(next: boolean) {
    if (invite.isPending) return;
    if (!next) {
      setValues(empty);
      setErrors({});
    }
    onOpenChange(next);
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    const missing: Record<string, string> = {};
    for (const [key, value] of Object.entries(values)) {
      if (value.trim() === '') missing[key] = t('common:validation.required');
    }
    setErrors(missing);
    if (Object.keys(missing).length > 0) return;
    try {
      const account = await invite.mutateAsync({
        first_name: values.first_name.trim(),
        last_name: values.last_name.trim(),
        email: values.email.trim(),
      });
      toast({ tone: 'success', title: t('admins.invite.sent', { email: account.email }) });
      close(false);
    } catch (error) {
      const apiError = normalizeError(error);
      if (Object.keys(apiError.fields).length > 0) setErrors(apiError.fields);
      else if (apiError.status === 409) setErrors({ email: errorMessage(apiError, t) });
      else toastError(apiError, t);
    }
  }

  const field = (key: keyof typeof empty) => ({
    value: values[key],
    error: errors[key],
    onChange: (event: { target: { value: string } }) =>
      setValues((current) => ({ ...current, [key]: event.target.value })),
  });

  return (
    <Dialog
      open={open}
      onOpenChange={close}
      title={t('admins.invite.title')}
      description={t('admins.invite.description')}
      size="sm"
      dismissible={!invite.isPending}
      footer={
        <>
          <Button variant="secondary" onClick={() => close(false)} disabled={invite.isPending}>
            {t('common:ui.cancel')}
          </Button>
          <Button type="submit" form={formId} loading={invite.isPending}>
            {t('admins.invite.submit')}
          </Button>
        </>
      }
    >
      <form id={formId} onSubmit={submit} noValidate className="flex flex-col gap-3">
        <Input
          label={t('admins.invite.first_name')}
          maxLength={80}
          required
          {...field('first_name')}
        />
        <Input
          label={t('admins.invite.last_name')}
          maxLength={80}
          required
          {...field('last_name')}
        />
        <Input
          label={t('admins.invite.email')}
          type="email"
          maxLength={254}
          required
          autoComplete="off"
          {...field('email')}
        />
      </form>
    </Dialog>
  );
}
