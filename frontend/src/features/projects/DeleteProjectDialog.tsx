import { Check, Copy } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { Input } from '@/components/ui/Input';
import { toast, toastError } from '@/lib/toast';
import type { Project } from './api';
import { useDeleteProject } from './queries';

export interface DeleteProjectDialogProps {
  project: Project;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onDeleted?: () => void;
}

/**
 * Deleting a project removes every source, theme and synthesis, so the owner
 * types its name first (GitHub-style). A copy button saves typing a long title.
 */
export function DeleteProjectDialog({
  project,
  open,
  onOpenChange,
  onDeleted,
}: DeleteProjectDialogProps) {
  const { t } = useTranslation(['projects', 'common']);
  const remove = useDeleteProject();
  const [typed, setTyped] = useState('');
  const [copied, setCopied] = useState(false);
  const [wasOpen, setWasOpen] = useState(open);
  if (open !== wasOpen) {
    setWasOpen(open);
    if (open) {
      setTyped('');
      setCopied(false);
    }
  }
  const matches = typed.trim() === project.title.trim();

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(project.title);
      setCopied(true);
    } catch {
      // Clipboard blocked: the name is still there to type.
    }
  };

  const confirm = () => {
    if (!matches) return;
    remove.mutate(project.id, {
      onSuccess: () => {
        toast({ tone: 'success', title: t('toast.deleted') });
        onOpenChange(false);
        onDeleted?.();
      },
      onError: (error) => toastError(error, t),
    });
  };

  return (
    <Dialog
      open={open}
      onOpenChange={onOpenChange}
      size="sm"
      dismissible={!remove.isPending}
      title={t('delete.title', { title: project.title })}
      description={t('delete.body')}
      footer={
        <>
          <Button
            variant="secondary"
            onClick={() => onOpenChange(false)}
            disabled={remove.isPending}
          >
            {t('common:ui.cancel')}
          </Button>
          <Button
            variant="danger"
            type="submit"
            form={`delete-${project.id}`}
            disabled={!matches}
            loading={remove.isPending}
          >
            {t('delete.confirm')}
          </Button>
        </>
      }
    >
      <form
        id={`delete-${project.id}`}
        className="flex flex-col gap-3"
        onSubmit={(event) => {
          event.preventDefault();
          confirm();
        }}
      >
        <p className="text-sm text-muted">{t('delete.type_to_confirm')}</p>
        <div className="flex items-center gap-2 rounded-lg border border-border bg-surface py-1.5 ps-3 pe-1.5">
          <code className="min-w-0 flex-1 truncate font-mono text-sm text-fg select-all">
            {project.title}
          </code>
          <Button
            type="button"
            variant="ghost"
            size="sm"
            onClick={() => void copy()}
            aria-label={t('delete.copy_name')}
          >
            {copied ? (
              <Check aria-hidden="true" className="size-4 text-success" />
            ) : (
              <Copy aria-hidden="true" className="size-4" />
            )}
            {copied ? t('delete.copied') : t('delete.copy')}
          </Button>
        </div>
        <Input
          label={t('delete.name_label')}
          value={typed}
          autoComplete="off"
          spellCheck={false}
          onChange={(event) => setTyped(event.target.value)}
          onPaste={() => setCopied(false)}
        />
      </form>
    </Dialog>
  );
}
