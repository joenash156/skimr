import {
  BookMarked,
  ClipboardPaste,
  ExternalLink,
  FileUp,
  MoreHorizontal,
  Pencil,
  RotateCcw,
  Trash2,
} from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { SourceTypeBadge } from '@/components/research/SourceTypeBadge';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { ConfirmDialog } from '@/components/ui/ConfirmDialog';
import { DropdownMenu, type DropdownMenuItem } from '@/components/ui/DropdownMenu';
import { EmptyState } from '@/components/ui/EmptyState';
import { Skeleton } from '@/components/ui/Skeleton';
import { CitationChaseDialog } from '@/features/discover/CitationChaseDialog';
import { useWorkspace } from '@/features/projects/workspace/ProjectWorkspace';
import { errorMessage } from '@/lib/api/errors';
import { toast, toastError } from '@/lib/toast';
import { AddLinkDialog } from './AddLinkDialog';
import { AddSourceMenu, type AddSourceKind } from './AddSourceMenu';
import { listSourceFiles, type Job, type Source } from './api';
import { EditSourceDialog } from './EditSourceDialog';
import { PasteTextDialog } from './PasteTextDialog';
import { useDeleteSource, useJobPolling, useRetrySource, useSources } from './queries';
import { SourceStatusCell } from './SourceStatusCell';
import { UploadPdfDialog } from './UploadPdfDialog';

/** Images join with their dialog in R5. */
const AVAILABLE: readonly AddSourceKind[] = ['pdf', 'link', 'text', 'find'];

/** What the "Paste text" fallback of an unreadable link starts from. */
export type PastePrefill = { title?: string | null; url?: string | null };

/**
 * The Sources tab (spec 5.3, F06): add sources, watch them process, fix their
 * citations, retry or delete them.
 */
export function SourcesTab() {
  const { t } = useTranslation(['sources', 'common']);
  const { project, canEdit } = useWorkspace();
  const navigate = useNavigate();
  const sources = useSources(project.id);
  const jobs = useJobPolling(project.id, sources.data);
  const [uploading, setUploading] = useState(false);
  const [linking, setLinking] = useState(false);
  const [pasting, setPasting] = useState<PastePrefill | null>(null);

  const choose = (kind: AddSourceKind) => {
    if (kind === 'pdf') setUploading(true);
    else if (kind === 'link') setLinking(true);
    else if (kind === 'text') setPasting({});
    else if (kind === 'find') void navigate(`/projects/${project.id}/find`);
  };

  const list = sources.data ?? [];

  return (
    <section aria-labelledby="sources-heading" className="flex flex-col gap-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h2 id="sources-heading" className="text-lg font-semibold">
          {t('table.label')}
          {list.length > 0 && (
            <span className="ms-2 text-sm font-normal text-muted">{list.length}</span>
          )}
        </h2>
        {canEdit && <AddSourceMenu onChoose={choose} available={AVAILABLE} />}
      </div>

      {sources.isPending ? (
        <div className="flex flex-col gap-2" aria-hidden="true">
          {Array.from({ length: 4 }, (_, index) => (
            <Skeleton key={index} className="h-16 w-full" />
          ))}
        </div>
      ) : sources.isError ? (
        <Alert tone="danger" title={t('load_failed')}>
          {errorMessage(sources.error, t)}{' '}
          <button
            type="button"
            className="font-medium underline"
            onClick={() => void sources.refetch()}
          >
            {t('common:actions.retry')}
          </button>
        </Alert>
      ) : list.length === 0 ? (
        <EmptyState
          icon={FileUp}
          title={t('empty.title')}
          description={canEdit ? t('empty.body') : t('empty.viewer')}
          action={
            canEdit ? (
              <Button onClick={() => setUploading(true)}>
                <FileUp aria-hidden="true" className="size-4" />
                {t('add.pdf')}
              </Button>
            ) : undefined
          }
        />
      ) : (
        <div className="overflow-hidden rounded-card border border-border">
          <div
            aria-hidden="true"
            className="hidden grid-cols-[minmax(0,1fr)_9rem_4rem_12rem_3rem] gap-4 border-b border-border bg-surface px-4 py-2.5 text-xs font-medium text-muted md:grid"
          >
            <span>{t('table.title')}</span>
            <span>{t('table.type')}</span>
            <span>{t('table.year')}</span>
            <span>{t('table.status')}</span>
            <span className="sr-only">{t('table.actions')}</span>
          </div>
          <ul aria-label={t('table.label')} className="divide-y divide-border">
            {list.map((source) => (
              <SourceRow
                key={source.id}
                projectId={project.id}
                source={source}
                job={source.job ? (jobs.get(source.job.id) ?? source.job) : null}
                canEdit={canEdit}
                onUpload={() => setUploading(true)}
                onPaste={setPasting}
              />
            ))}
          </ul>
        </div>
      )}

      {canEdit && (
        <>
          <UploadPdfDialog projectId={project.id} open={uploading} onOpenChange={setUploading} />
          <AddLinkDialog projectId={project.id} open={linking} onOpenChange={setLinking} />
          <PasteTextDialog
            projectId={project.id}
            open={pasting !== null}
            onOpenChange={(open) => !open && setPasting(null)}
            initial={pasting ?? undefined}
          />
        </>
      )}
    </section>
  );
}

/** "Mensah, Owusu" or "Mensah and 4 more", then the venue. */
function authorLine(source: Source, more: (first: string, count: number) => string): string | null {
  const names = source.authors.map((author) => author.family || author.given).filter(Boolean);
  if (names.length === 0) return source.venue ?? null;
  const people = names.length > 2 ? more(names[0] ?? '', names.length - 1) : names.join(', ');
  return source.venue ? `${people} · ${source.venue}` : people;
}

function SourceRow({
  projectId,
  source,
  job,
  canEdit,
  onUpload,
  onPaste,
}: {
  projectId: string;
  source: Source;
  job: Job | null;
  canEdit: boolean;
  onUpload: () => void;
  onPaste: (prefill: PastePrefill) => void;
}) {
  const { t } = useTranslation(['sources', 'common']);
  const [editing, setEditing] = useState(false);
  const [deleting, setDeleting] = useState(false);
  const [chasing, setChasing] = useState(false);
  const remove = useDeleteSource(projectId);
  const retry = useRetrySource(projectId);
  const title = source.title ?? t('table.untitled');
  const running = job !== null && (job.status === 'queued' || job.status === 'running');
  const byline = authorLine(source, (first, count) => t('table.authors_more', { first, count }));

  const viewOriginal = async () => {
    // Open the tab now (a popup opened after an await is often blocked), then point it at the signed URL.
    const tab = window.open('', '_blank');
    try {
      const files = await listSourceFiles(projectId, source.id);
      const first = files[0];
      if (!first) throw new Error('no file');
      if (tab) {
        tab.opener = null;
        tab.location.href = first.url;
      }
    } catch (error) {
      tab?.close();
      toastError(error, t, t('open_failed'));
    }
  };

  const items: DropdownMenuItem[] = [];
  if (source.source_type === 'pdf' || source.source_type === 'images') {
    items.push({
      key: 'view',
      label: t('actions.view'),
      icon: ExternalLink,
      onSelect: () => void viewOriginal(),
    });
  }
  if (source.status === 'ready' || source.status === 'abstract_only') {
    items.push({
      key: 'chase',
      label: t('actions.chase'),
      icon: BookMarked,
      onSelect: () => setChasing(true),
    });
  }
  if (canEdit) {
    items.push({
      key: 'edit',
      label: t('actions.edit'),
      icon: Pencil,
      onSelect: () => setEditing(true),
    });
    if ((source.status === 'failed' || source.status === 'unreadable') && !running) {
      items.push({
        key: 'retry',
        label: t('actions.retry'),
        icon: RotateCcw,
        onSelect: () =>
          retry.mutate(source.id, {
            onSuccess: () => toast({ title: t('retry.queued') }),
            onError: (error) => toastError(error, t),
          }),
      });
    }
    items.push(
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

  return (
    <li className="grid grid-cols-[minmax(0,1fr)_auto] items-start gap-x-4 gap-y-2 px-4 py-3 md:grid-cols-[minmax(0,1fr)_9rem_4rem_12rem_3rem] md:items-center">
      <div className="flex min-w-0 flex-col gap-0.5">
        <span className="font-medium break-words text-fg">{title}</span>
        {byline && <span className="truncate text-xs text-muted">{byline}</span>}
      </div>
      <div className="row-start-2 flex flex-wrap items-center gap-2 md:row-start-auto md:contents">
        <span className="md:block">
          <SourceTypeBadge source={source} />
        </span>
        <span className="text-sm text-muted md:block">{source.year ?? '—'}</span>
        <span className="w-full md:w-auto">
          <SourceStatusCell source={source} job={job} />
        </span>
      </div>
      {canEdit && source.source_type === 'url' && source.status === 'unreadable' && !running && (
        <div className="col-span-full flex flex-col gap-2 rounded-control border border-warning/40 bg-bg px-3 py-2.5 sm:flex-row sm:items-center sm:justify-between">
          <p className="text-sm">
            <span className="font-medium">{t('unreadable.title')}</span>{' '}
            <span className="text-muted">{t('unreadable.body')}</span>
          </p>
          <div className="flex shrink-0 gap-2">
            <Button size="sm" variant="secondary" onClick={onUpload}>
              <FileUp aria-hidden="true" className="size-4" />
              {t('unreadable.upload')}
            </Button>
            <Button
              size="sm"
              variant="secondary"
              onClick={() => onPaste({ title: source.title, url: source.url ?? null })}
            >
              <ClipboardPaste aria-hidden="true" className="size-4" />
              {t('unreadable.paste')}
            </Button>
          </div>
        </div>
      )}
      <div className="col-start-2 row-start-1 flex justify-end md:col-start-auto md:row-start-auto">
        {items.length > 0 && (
          <DropdownMenu
            trigger={
              <Button
                variant="ghost"
                size="sm"
                className="px-2"
                aria-label={t('actions.menu', { title })}
              >
                <MoreHorizontal aria-hidden="true" className="size-4" />
              </Button>
            }
            items={items}
          />
        )}
      </div>

      <CitationChaseDialog
        projectId={projectId}
        sourceId={source.id}
        title={title}
        canEdit={canEdit}
        open={chasing}
        onOpenChange={setChasing}
      />
      {canEdit && (
        <>
          <EditSourceDialog
            projectId={projectId}
            source={source}
            open={editing}
            onOpenChange={setEditing}
          />
          <ConfirmDialog
            open={deleting}
            onOpenChange={setDeleting}
            tone="danger"
            title={t('delete.title')}
            description={t('delete.body', { title })}
            confirmLabel={t('delete.confirm')}
            onConfirm={async () => {
              try {
                await remove.mutateAsync(source.id);
                toast({ tone: 'success', title: t('delete.deleted') });
              } catch (error) {
                toastError(error, t);
              }
            }}
          />
        </>
      )}
    </li>
  );
}
