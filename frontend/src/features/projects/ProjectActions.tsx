import { Archive, ArchiveRestore, FolderOpen, MoreHorizontal, Pencil, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/Button';
import { ConfirmDialog } from '@/components/ui/ConfirmDialog';
import { DropdownMenu, type DropdownMenuItem } from '@/components/ui/DropdownMenu';
import { toast, toastError } from '@/lib/toast';
import type { Project } from './api';
import { ProjectFormDialog } from './ProjectFormDialog';
import { useDeleteProject, useUpdateProject } from './queries';

export interface ProjectActionsProps {
  project: Project;
  /** Hide "Open" where the user is already in the project. */
  showOpen?: boolean;
  onDeleted?: () => void;
}

/**
 * The "..." menu of a project. Only what the user's role allows is offered
 * (editors edit; only the owner archives or deletes); the API checks again.
 */
export function ProjectActions({ project, showOpen = true, onDeleted }: ProjectActionsProps) {
  const { t } = useTranslation('projects');
  const [editing, setEditing] = useState(false);
  const [deleting, setDeleting] = useState(false);
  const update = useUpdateProject(project.id);
  const remove = useDeleteProject();
  const isOwner = project.role === 'owner';
  const archived = project.status === 'archived';

  const setStatus = (status: Project['status']) =>
    update.mutate(
      { status },
      {
        onSuccess: () =>
          toast({
            tone: 'success',
            title: t(status === 'archived' ? 'toast.archived' : 'toast.restored'),
          }),
        onError: (error) => toastError(error, t),
      },
    );

  const items: DropdownMenuItem[] = [];
  if (showOpen)
    items.push({
      key: 'open',
      label: t('actions.open'),
      icon: FolderOpen,
      to: `/projects/${project.id}`,
    });
  if (project.role !== 'viewer') {
    items.push({
      key: 'edit',
      label: t('actions.edit'),
      icon: Pencil,
      onSelect: () => setEditing(true),
    });
  }
  if (isOwner) {
    items.push(
      archived
        ? {
            key: 'restore',
            label: t('actions.restore'),
            icon: ArchiveRestore,
            onSelect: () => setStatus('active'),
          }
        : {
            key: 'archive',
            label: t('actions.archive'),
            icon: Archive,
            onSelect: () => setStatus('archived'),
          },
      { type: 'separator', key: 'sep' },
      {
        key: 'delete',
        label: t('actions.delete'),
        icon: Trash2,
        tone: 'danger',
        onSelect: () => setDeleting(true),
      },
    );
  }
  if (items.length === 0) return null;

  return (
    <>
      <DropdownMenu
        trigger={
          <Button
            variant="ghost"
            size="sm"
            aria-label={t('actions.menu', { title: project.title })}
            className="px-2"
          >
            <MoreHorizontal aria-hidden="true" className="size-4" />
          </Button>
        }
        items={items}
      />
      <ProjectFormDialog open={editing} onOpenChange={setEditing} project={project} />
      <ConfirmDialog
        open={deleting}
        onOpenChange={setDeleting}
        tone="danger"
        title={t('delete.title', { title: project.title })}
        description={t('delete.body')}
        confirmLabel={t('delete.confirm')}
        onConfirm={async () => {
          try {
            await remove.mutateAsync(project.id);
            toast({ tone: 'success', title: t('toast.deleted') });
            setDeleting(false);
            onDeleted?.();
          } catch (error) {
            toastError(error, t);
          }
        }}
      />
    </>
  );
}
