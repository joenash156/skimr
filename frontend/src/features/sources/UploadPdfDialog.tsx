import { CheckCircle2, FileText, Trash2, TriangleAlert, Upload } from 'lucide-react';
import { useId, useRef, useState, type DragEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { ProgressBar } from '@/components/ui/ProgressBar';
import { errorMessage } from '@/lib/api/errors';
import { cn } from '@/lib/cn';
import { formatBytes } from '@/lib/format';
import { toast } from '@/lib/toast';
import { uploadPdf } from './api';
import { useRefreshSources } from './queries';

/** Spec 5.3 / 6.6: PDFs only, 10 MB each. The API checks again (first bytes, size, duplicates). */
export const MAX_PDF_BYTES = 10 * 1024 * 1024;

type ItemState =
  | { kind: 'waiting' }
  | { kind: 'rejected'; reason: string }
  | { kind: 'uploading'; percent: number }
  | { kind: 'added' }
  | { kind: 'failed'; reason: string };

interface QueueItem {
  key: string;
  file: File;
  state: ItemState;
}

function isPdf(file: File): boolean {
  return file.type === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf');
}

export interface UploadPdfDialogProps {
  projectId: string;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}

/**
 * Upload PDFs (spec 5.3): drag and drop or a file picker, checked here first,
 * then sent one at a time with a progress bar. A file the API refuses (too
 * large, not a real PDF, a duplicate, a quota) shows the API's message on its
 * row; the others still go through.
 */
export function UploadPdfDialog({ projectId, open, onOpenChange }: UploadPdfDialogProps) {
  const { t, i18n } = useTranslation(['sources', 'common']);
  const inputId = useId();
  const inputRef = useRef<HTMLInputElement>(null);
  const [queue, setQueue] = useState<QueueItem[]>([]);
  const [running, setRunning] = useState(false);
  const [dragging, setDragging] = useState(false);
  const refresh = useRefreshSources(projectId);

  const waiting = queue.filter((item) => item.state.kind === 'waiting');
  const finished =
    queue.length > 0 &&
    !running &&
    waiting.length === 0 &&
    queue.some((item) => item.state.kind !== 'rejected');
  const done = queue.filter(
    (item) => item.state.kind === 'added' || item.state.kind === 'failed',
  ).length;

  const close = (next: boolean) => {
    if (running) return;
    if (!next) setQueue([]);
    onOpenChange(next);
  };

  const add = (files: FileList | File[]) => {
    setQueue((current) => {
      const next = [...current];
      for (const file of Array.from(files)) {
        const key = `${file.name}:${file.size}:${file.lastModified}`;
        // The same file picked twice is listed once.
        if (next.some((item) => item.key === key)) continue;
        let state: ItemState = { kind: 'waiting' };
        if (!isPdf(file)) state = { kind: 'rejected', reason: t('upload.errors.not_pdf') };
        else if (file.size > MAX_PDF_BYTES)
          state = { kind: 'rejected', reason: t('upload.errors.too_large') };
        next.push({ key, file, state });
      }
      return next;
    });
  };

  const setState = (key: string, state: ItemState) =>
    setQueue((current) => current.map((item) => (item.key === key ? { ...item, state } : item)));

  const start = async () => {
    setRunning(true);
    let added = 0;
    for (const item of waiting) {
      setState(item.key, { kind: 'uploading', percent: 0 });
      try {
        await uploadPdf(projectId, item.file, (percent) =>
          setState(item.key, { kind: 'uploading', percent }),
        );
        setState(item.key, { kind: 'added' });
        added += 1;
        refresh();
      } catch (error) {
        setState(item.key, { kind: 'failed', reason: errorMessage(error, t) });
      }
    }
    setRunning(false);
    if (added > 0) toast({ tone: 'success', title: t('upload.added_toast', { count: added }) });
  };

  const onDrop = (event: DragEvent) => {
    event.preventDefault();
    setDragging(false);
    if (!running && event.dataTransfer.files.length > 0) add(event.dataTransfer.files);
  };

  return (
    <Dialog
      open={open}
      onOpenChange={close}
      dismissible={!running}
      size="lg"
      title={t('upload.title')}
      description={t('upload.description')}
      footer={
        finished ? (
          <Button onClick={() => close(false)}>{t('upload.done')}</Button>
        ) : (
          <>
            <Button variant="secondary" onClick={() => close(false)} disabled={running}>
              {t('common:ui.cancel')}
            </Button>
            <Button onClick={() => void start()} loading={running} disabled={waiting.length === 0}>
              {running
                ? t('upload.uploading', { done, total: done + waiting.length })
                : t('upload.start', { count: waiting.length })}
            </Button>
          </>
        )
      }
    >
      <div className="flex flex-col gap-4">
        <div
          onDragOver={(event) => {
            event.preventDefault();
            if (!running) setDragging(true);
          }}
          onDragLeave={() => setDragging(false)}
          onDrop={onDrop}
          className={cn(
            'flex flex-col items-center gap-2 rounded-card border-2 border-dashed px-6 py-8 text-center transition-colors',
            dragging ? 'border-primary bg-primary-subtle' : 'border-border bg-surface',
          )}
        >
          <span className="flex size-11 items-center justify-center rounded-full border border-border bg-bg text-muted">
            <Upload aria-hidden="true" className="size-5" />
          </span>
          <p className="text-sm text-fg">
            {t('upload.drop')}{' '}
            <label
              htmlFor={inputId}
              className="cursor-pointer font-medium text-primary underline-offset-2 hover:underline"
            >
              {t('upload.browse')}
            </label>
          </p>
          <p className="text-xs text-muted">{t('upload.rules')}</p>
          <input
            ref={inputRef}
            id={inputId}
            type="file"
            accept="application/pdf,.pdf"
            multiple
            disabled={running}
            className="sr-only"
            onChange={(event) => {
              if (event.target.files) add(event.target.files);
              event.target.value = '';
            }}
          />
        </div>

        {queue.length > 0 && (
          <ul
            aria-label={t('upload.queue_label')}
            className="flex flex-col divide-y divide-border rounded-card border border-border"
          >
            {queue.map((item) => (
              <li key={item.key} className="flex items-center gap-3 px-3 py-2.5">
                <FileText aria-hidden="true" className="size-4 shrink-0 text-muted" />
                <div className="flex min-w-0 flex-1 flex-col gap-1">
                  <div className="flex items-baseline justify-between gap-3">
                    <span className="truncate text-sm font-medium">{item.file.name}</span>
                    <span className="shrink-0 text-xs text-muted">
                      {formatBytes(item.file.size, i18n.language)}
                    </span>
                  </div>
                  <ItemStatus state={item.state} />
                </div>
                {(item.state.kind === 'waiting' || item.state.kind === 'rejected') && !running && (
                  <Button
                    variant="ghost"
                    size="sm"
                    className="px-2"
                    aria-label={t('upload.remove', { name: item.file.name })}
                    onClick={() =>
                      setQueue((current) => current.filter((other) => other.key !== item.key))
                    }
                  >
                    <Trash2 aria-hidden="true" className="size-4" />
                  </Button>
                )}
              </li>
            ))}
          </ul>
        )}

        <p className="text-xs text-muted">{t('upload.privacy')}</p>
      </div>
    </Dialog>
  );
}

function ItemStatus({ state }: { state: ItemState }) {
  const { t } = useTranslation('sources');
  switch (state.kind) {
    case 'waiting':
      return <span className="text-xs text-muted">{t('upload.status.waiting')}</span>;
    case 'uploading':
      return (
        <ProgressBar
          value={state.percent}
          label={t('upload.status.uploading', { percent: state.percent })}
        />
      );
    case 'added':
      return (
        <span className="inline-flex items-center gap-1 text-xs font-medium text-success">
          <CheckCircle2 aria-hidden="true" className="size-3.5" />
          {t('upload.status.added')}
        </span>
      );
    case 'rejected':
    case 'failed':
      return (
        <span className="inline-flex items-start gap-1 text-xs text-danger">
          <TriangleAlert aria-hidden="true" className="mt-px size-3.5 shrink-0" />
          {state.kind === 'failed' ? `${t('upload.status.failed')}: ${state.reason}` : state.reason}
        </span>
      );
  }
}
