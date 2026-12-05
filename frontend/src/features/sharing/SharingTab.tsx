import { Check, Copy, Lock, Send, UserPlus, Users } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Alert } from '@/components/ui/Alert';
import { Badge } from '@/components/ui/Badge';
import { Button } from '@/components/ui/Button';
import { Card } from '@/components/ui/Card';
import { ConfirmDialog } from '@/components/ui/ConfirmDialog';
import { EmptyState } from '@/components/ui/EmptyState';
import { Input } from '@/components/ui/Input';
import { Select } from '@/components/ui/Select';
import { Skeleton } from '@/components/ui/Skeleton';
import { useWorkspace } from '@/features/projects/workspace/ProjectWorkspace';
import { errorMessage, normalizeError } from '@/lib/api/errors';
import { formatDate } from '@/lib/format';
import type { MemberRole, ProjectMember } from './api';
import { useInviteMember, useMembers, useRemoveMember } from './queries';

const ROLES: readonly MemberRole[] = ['editor', 'viewer'];

/** Sharing (spec 5.3, F18): the owner invites people as editors or viewers and removes them. */
export function SharingTab() {
  const { t } = useTranslation(['sharing', 'projects', 'common']);
  const { project } = useWorkspace();
  const isOwner = project.role === 'owner';

  return (
    <section aria-labelledby="sharing-heading" className="flex flex-col gap-4">
      <div>
        <h2 id="sharing-heading" className="text-lg font-semibold">
          {t('title')}
        </h2>
        <p className="text-sm text-muted">{t('description')}</p>
      </div>
      {isOwner ? (
        <OwnerSharing projectId={project.id} />
      ) : (
        <EmptyState
          icon={Lock}
          title={t('not_owner.title')}
          description={t(
            project.role === 'editor' ? 'not_owner.body_editor' : 'not_owner.body_viewer',
          )}
        />
      )}
    </section>
  );
}

function OwnerSharing({ projectId }: { projectId: string }) {
  const { t, i18n } = useTranslation(['sharing', 'projects', 'common']);
  const members = useMembers(projectId);
  const invite = useInviteMember(projectId);
  const remove = useRemoveMember(projectId);
  const [email, setEmail] = useState('');
  const [role, setRole] = useState<MemberRole>('editor');
  const [emailError, setEmailError] = useState<string | undefined>();
  const [sent, setSent] = useState<{ email: string; link: string } | null>(null);
  const [message, setMessage] = useState<{ tone: 'success' | 'danger'; text: string } | null>(null);
  const [removing, setRemoving] = useState<ProjectMember | null>(null);

  const send = async (to: string, as: MemberRole) => {
    setMessage(null);
    setEmailError(undefined);
    try {
      const result = await invite.mutateAsync({ email: to, role: as });
      setSent({ email: result.member.email, link: result.invite_link });
      setEmail('');
    } catch (error) {
      setSent(null);
      const fieldError = normalizeError(error).fields.email;
      if (fieldError) setEmailError(fieldError);
      else setMessage({ tone: 'danger', text: errorMessage(error, t) });
    }
  };

  const submit = (event: FormEvent) => {
    event.preventDefault();
    void send(email.trim(), role);
  };

  const confirmRemove = async () => {
    if (!removing) return;
    setMessage(null);
    try {
      await remove.mutateAsync(removing.id);
      setMessage({
        tone: 'success',
        text: t(removing.status === 'accepted' ? 'removed' : 'cancelled', {
          email: removing.email,
        }),
      });
      if (sent?.email === removing.email) setSent(null);
      setRemoving(null);
    } catch (error) {
      setRemoving(null);
      setMessage({ tone: 'danger', text: errorMessage(error, t) });
    }
  };

  const list = members.data?.members ?? [];

  return (
    <div className="grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
      <Card className="flex flex-col gap-4 self-start">
        <div className="flex items-start gap-3">
          <UserPlus aria-hidden="true" className="mt-0.5 size-5 shrink-0 text-primary" />
          <div>
            <h3 className="font-medium">{t('invite.title')}</h3>
            <p className="text-sm text-muted">{t('invite.description')}</p>
          </div>
        </div>
        <form onSubmit={submit} className="flex flex-col gap-3" noValidate>
          <Input
            label={t('invite.email')}
            type="email"
            autoComplete="off"
            required
            maxLength={254}
            value={email}
            error={emailError}
            onChange={(event) => setEmail(event.target.value)}
          />
          <Select
            label={t('invite.role')}
            value={role}
            onChange={(event) => setRole(event.target.value as MemberRole)}
            options={ROLES.map((value) => ({ value, label: t(`invite.role_${value}`) }))}
          />
          <div>
            <Button type="submit" loading={invite.isPending} disabled={email.trim() === ''}>
              <Send aria-hidden="true" className="size-4" />
              {t('invite.send')}
            </Button>
          </div>
        </form>
        {sent && <InviteLink email={sent.email} link={sent.link} />}
      </Card>

      <Card className="flex flex-col gap-4">
        <div className="flex items-start gap-3">
          <Users aria-hidden="true" className="mt-0.5 size-5 shrink-0 text-primary" />
          <h3 className="font-medium">{t('members.title')}</h3>
        </div>
        {message && <Alert tone={message.tone}>{message.text}</Alert>}
        {members.isPending ? (
          <div className="flex flex-col gap-3">
            <Skeleton className="h-12 w-full" />
            <Skeleton className="h-12 w-full" />
          </div>
        ) : members.isError ? (
          <Alert tone="danger">{errorMessage(members.error, t)}</Alert>
        ) : (
          <ul className="flex flex-col divide-y divide-border">
            {members.data && (
              <li className="flex flex-wrap items-center gap-x-3 gap-y-1 py-3 first:pt-0">
                <Person name={members.data.owner.name} email={members.data.owner.email} />
                <Badge className="ms-auto">{t('projects:role.owner')}</Badge>
              </li>
            )}
            {list.map((member) => (
              <li
                key={member.id}
                className="flex flex-wrap items-center gap-x-3 gap-y-2 py-3 last:pb-0"
              >
                <Person name={member.name} email={member.email} />
                <div className="ms-auto flex flex-wrap items-center gap-2">
                  <Badge>{t(`projects:role.${member.role}`)}</Badge>
                  {member.status === 'invited' && member.expires_at && (
                    <Badge tone="primary">
                      {t('members.pending', {
                        date: formatDate(member.expires_at, i18n.language),
                      })}
                    </Badge>
                  )}
                  {member.status === 'expired' && (
                    <>
                      <Badge tone="warning">{t('members.expired')}</Badge>
                      <Button
                        size="sm"
                        variant="secondary"
                        disabled={invite.isPending}
                        onClick={() => void send(member.email, member.role)}
                      >
                        {t('members.send_again')}
                      </Button>
                    </>
                  )}
                  <Button size="sm" variant="ghost" onClick={() => setRemoving(member)}>
                    {t(member.status === 'accepted' ? 'members.remove' : 'members.cancel')}
                  </Button>
                </div>
              </li>
            ))}
          </ul>
        )}
        {members.isSuccess && list.length === 0 && (
          <p className="text-sm text-muted">{t('members.empty')}</p>
        )}
      </Card>

      <ConfirmDialog
        open={removing !== null}
        onOpenChange={(open) => !open && setRemoving(null)}
        tone="danger"
        title={t(removing?.status === 'accepted' ? 'confirm.remove_title' : 'confirm.cancel_title')}
        description={t(
          removing?.status === 'accepted' ? 'confirm.remove_body' : 'confirm.cancel_body',
          { email: removing?.email ?? '' },
        )}
        confirmLabel={t(
          removing?.status === 'accepted' ? 'confirm.remove_action' : 'confirm.cancel_action',
        )}
        onConfirm={confirmRemove}
      />
    </div>
  );
}

function Person({ name, email }: { name: string | null; email: string }) {
  return (
    <div className="min-w-0">
      <p className="truncate text-sm font-medium">{name ?? email}</p>
      {name && <p className="truncate text-xs text-muted">{email}</p>}
    </div>
  );
}

/** After sending: the link too, in case the email doesn't arrive (spam, budget, settings). */
function InviteLink({ email, link }: { email: string; link: string }) {
  const { t } = useTranslation('sharing');
  const [copied, setCopied] = useState(false);

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(link);
      setCopied(true);
      setTimeout(() => setCopied(false), 2000);
    } catch {
      // No clipboard access (old browser, permissions): the link stays selectable.
    }
  };

  return (
    <Alert tone="success" title={t('invite.sent', { email })}>
      <p>{t('invite.link_hint')}</p>
      <div className="mt-2 flex items-center gap-2">
        <Input
          label={t('invite.link')}
          hideLabel
          readOnly
          value={link}
          onFocus={(event) => event.target.select()}
          className="min-w-0 flex-1"
        />
        <Button size="sm" variant="secondary" onClick={() => void copy()}>
          {copied ? (
            <Check aria-hidden="true" className="size-4" />
          ) : (
            <Copy aria-hidden="true" className="size-4" />
          )}
          {copied ? t('invite.copied') : t('invite.copy')}
        </Button>
      </div>
    </Alert>
  );
}
