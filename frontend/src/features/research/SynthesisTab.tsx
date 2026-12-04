import { FileText, Loader2, NotebookPen, Pencil, Plus, Sparkles, Trash2 } from 'lucide-react';
import { Fragment, useCallback, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { useQueryClient } from '@tanstack/react-query';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { ConfirmDialog } from '@/components/ui/ConfirmDialog';
import { EmptyState } from '@/components/ui/EmptyState';
import { ProgressBar } from '@/components/ui/ProgressBar';
import { Select } from '@/components/ui/Select';
import { Skeleton } from '@/components/ui/Skeleton';
import { Textarea } from '@/components/ui/Textarea';
import { useWorkspace } from '@/features/projects/workspace/ProjectWorkspace';
import type { Job } from '@/features/sources/api';
import { errorMessage } from '@/lib/api/errors';
import { formatDate } from '@/lib/format';
import { toast, toastError } from '@/lib/toast';
import type { Finding, Synthesis, SynthesisItem, SynthesisOperation } from './api';
import { FindingBlock, InterpretationBlock } from './evidence/EvidenceBlocks';
import {
  isRunning,
  researchKeys,
  useGenerateSynthesis,
  useSynthesis,
  useSyntheses,
  useUpdateSynthesis,
  useWatchedJob,
} from './queries';

const anchorOf = (key: number) => `finding-${key}`;

/** The Synthesis tab (spec 5.3, F11): findings and AI interpretations, visibly apart. */
export function SynthesisTab() {
  const { t, i18n } = useTranslation(['research', 'common']);
  const { project, canEdit } = useWorkspace();
  const client = useQueryClient();
  const [params, setParams] = useSearchParams();
  const list = useSyntheses(project.id);
  const generate = useGenerateSynthesis(project.id);
  const [confirming, setConfirming] = useState(false);

  const onDone = useCallback(
    (job: Job) => {
      void client.invalidateQueries({ queryKey: researchKeys.syntheses(project.id) });
      if (job.status === 'failed') toast({ tone: 'danger', title: t('synthesis.failed') });
      else setParams({}, { replace: true }); // show the new version
    },
    [client, project.id, t, setParams],
  );
  const job = useWatchedJob(list.data?.job, onDone);
  const running = isRunning(job);

  const versions = list.data?.versions ?? [];
  const selectedId = params.get('v') ?? versions[0]?.id;
  const synthesis = useSynthesis(project.id, selectedId);

  if (list.isPending) return <Skeleton className="h-96 w-full" />;
  if (list.isError) {
    return (
      <Alert tone="danger" title={t('synthesis.load_failed')}>
        {errorMessage(list.error, t)}
      </Alert>
    );
  }

  return (
    <section aria-labelledby="synthesis-heading" className="flex flex-col gap-5">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="flex flex-col gap-1">
          <h2 id="synthesis-heading" className="text-lg font-semibold">
            {t('synthesis.title')}
          </h2>
          <p className="text-xs text-muted">{t('synthesis.hint')}</p>
        </div>
        <div className="flex flex-wrap items-end gap-2">
          {versions.length > 1 && (
            <Select
              label={t('synthesis.version')}
              hideLabel
              value={selectedId}
              onChange={(event) => setParams({ v: event.target.value }, { replace: true })}
              options={versions.map((version) => ({
                value: version.id,
                label: t('synthesis.version_option', {
                  version: version.version,
                  date: formatDate(version.created_at, i18n.language),
                }),
              }))}
              className="w-56"
            />
          )}
          {canEdit && (
            <Button
              variant={versions.length > 0 ? 'secondary' : 'primary'}
              onClick={() => setConfirming(true)}
              disabled={running}
              loading={generate.isPending}
            >
              <Sparkles aria-hidden="true" className="size-4" />
              {versions.length > 0 ? t('synthesis.regenerate') : t('synthesis.generate')}
            </Button>
          )}
        </div>
      </div>

      {running && (
        <div
          role="status"
          className="flex flex-col gap-2 rounded-card border border-border bg-surface p-4"
        >
          <span className="inline-flex items-center gap-2 text-sm">
            <Loader2
              aria-hidden="true"
              className="size-4 animate-spin motion-reduce:animate-none"
            />
            {t('synthesis.running')}
          </span>
          <ProgressBar
            value={job.status === 'queued' ? undefined : job.progress}
            label={t('synthesis.running')}
          />
        </div>
      )}

      {versions.length === 0 ? (
        !running && (
          <EmptyState
            icon={FileText}
            title={t('synthesis.empty_title')}
            description={t('synthesis.empty_body')}
          />
        )
      ) : synthesis.isPending ? (
        <Skeleton className="h-96 w-full" />
      ) : synthesis.isError ? (
        <Alert tone="danger" title={t('synthesis.load_failed')}>
          {errorMessage(synthesis.error, t)}
        </Alert>
      ) : (
        <SynthesisView synthesis={synthesis.data} canEdit={canEdit} />
      )}

      <ConfirmDialog
        open={confirming}
        onOpenChange={setConfirming}
        title={
          versions.length > 0 ? t('synthesis.regenerate_title') : t('synthesis.generate_title')
        }
        description={t('synthesis.cost')}
        confirmLabel={versions.length > 0 ? t('synthesis.regenerate') : t('synthesis.generate')}
        onConfirm={async () => {
          try {
            await generate.mutateAsync();
          } catch (error) {
            toastError(error, t);
          }
        }}
      />
    </section>
  );
}

function SynthesisView({ synthesis, canEdit }: { synthesis: Synthesis; canEdit: boolean }) {
  const { t, i18n } = useTranslation('research');
  const { project } = useWorkspace();
  const update = useUpdateSynthesis(project.id, synthesis.id);

  // Findings are numbered in reading order, so interpretations can point at them.
  const numbers = new Map<number, { number: number; finding: Finding }>();
  for (const item of synthesis.items) {
    if (item.kind === 'finding' && item.finding)
      numbers.set(item.key, { number: numbers.size + 1, finding: item.finding });
  }

  const apply = (operations: SynthesisOperation[], done?: () => void) =>
    update.mutate(operations, {
      onSuccess: () => {
        toast({ tone: 'success', title: t('synthesis.saved') });
        done?.();
      },
      onError: (error) => toastError(error, t),
    });

  const items = synthesis.items;
  return (
    <article className="flex flex-col gap-4">
      <p className="text-xs text-muted">
        {t('synthesis.meta', {
          version: synthesis.version,
          date: formatDate(synthesis.created_at, i18n.language),
          count: numbers.size,
        })}
      </p>
      {synthesis.dropped_count > 0 && (
        <Alert tone="info">{t('synthesis.dropped', { count: synthesis.dropped_count })}</Alert>
      )}
      <Legend />
      <div className="flex flex-col gap-4 rounded-card border border-border bg-bg p-5 sm:p-8">
        {items.map((item, index) => {
          const next = items[index + 1];
          const endOfSection = canEdit && (!next || next.kind === 'heading');
          return (
            <Fragment key={item.key}>
              <ItemView
                item={item}
                numbers={numbers}
                canEdit={canEdit}
                pending={update.isPending}
                apply={apply}
              />
              {endOfSection && (
                <AddNote afterKey={item.key} pending={update.isPending} apply={apply} />
              )}
            </Fragment>
          );
        })}
      </div>
    </article>
  );
}

function Legend() {
  const { t } = useTranslation('research');
  return (
    <div className="flex flex-wrap gap-x-5 gap-y-2 text-xs text-muted">
      <span className="inline-flex items-center gap-1.5">
        <span className="size-3 rounded-full border border-border bg-surface" aria-hidden="true" />
        {t('synthesis.legend_finding')}
      </span>
      <span className="inline-flex items-center gap-1.5">
        <span
          className="size-3 rounded-[3px] border border-primary bg-primary-subtle"
          aria-hidden="true"
        />
        {t('synthesis.legend_interpretation')}
      </span>
      <span className="inline-flex items-center gap-1.5">
        <NotebookPen aria-hidden="true" className="size-3.5" />
        {t('synthesis.legend_note')}
      </span>
    </div>
  );
}

interface ItemProps {
  item: SynthesisItem;
  numbers: Map<number, { number: number; finding: Finding }>;
  canEdit: boolean;
  pending: boolean;
  apply: (operations: SynthesisOperation[], done?: () => void) => void;
}

function ItemView({ item, numbers, canEdit, pending, apply }: ItemProps) {
  const { t } = useTranslation('research');
  const [editing, setEditing] = useState(false);
  const [removing, setRemoving] = useState(false);

  if (item.kind === 'finding' && item.finding) {
    const entry = numbers.get(item.key);
    return (
      <FindingBlock
        finding={item.finding}
        id={anchorOf(item.key)}
        {...(entry ? { number: entry.number } : {})}
      />
    );
  }
  if (item.kind === 'interpretation') {
    const supports = (item.supported_by ?? []).flatMap((key) => {
      const entry = numbers.get(key);
      return entry ? [{ number: entry.number, anchor: anchorOf(key), finding: entry.finding }] : [];
    });
    return <InterpretationBlock text={item.text} supports={supports} />;
  }

  const isHeading = item.kind === 'heading';
  if (editing) {
    return (
      <EditText
        initial={item.text}
        label={isHeading ? t('synthesis.edit_heading') : t('synthesis.edit_note')}
        pending={pending}
        onCancel={() => setEditing(false)}
        onSave={(text) => apply([{ op: 'edit', key: item.key, text }], () => setEditing(false))}
      />
    );
  }

  const controls: ReactNode = canEdit && (
    <span className="flex shrink-0 gap-1 opacity-100 transition-opacity sm:opacity-0 sm:group-hover:opacity-100 sm:group-focus-within:opacity-100">
      <Button
        variant="ghost"
        size="sm"
        className="px-2"
        aria-label={t('synthesis.edit')}
        onClick={() => setEditing(true)}
      >
        <Pencil aria-hidden="true" className="size-3.5" />
      </Button>
      {!isHeading && (
        <Button
          variant="ghost"
          size="sm"
          className="px-2"
          aria-label={t('synthesis.remove_note')}
          onClick={() => setRemoving(true)}
        >
          <Trash2 aria-hidden="true" className="size-3.5" />
        </Button>
      )}
    </span>
  );

  return (
    <div className="group flex items-start justify-between gap-2">
      {isHeading ? (
        <h3 className="pt-2 text-lg font-semibold first:pt-0">{item.text}</h3>
      ) : (
        <p className="flex gap-2 rounded-control border-s-2 border-border bg-surface px-3 py-2 text-sm text-fg italic">
          <NotebookPen
            aria-hidden="true"
            className="mt-0.5 size-3.5 shrink-0 text-muted not-italic"
          />
          <span className="whitespace-pre-line">{item.text}</span>
        </p>
      )}
      {controls}
      {!isHeading && (
        <ConfirmDialog
          open={removing}
          onOpenChange={setRemoving}
          tone="danger"
          title={t('synthesis.remove_title')}
          confirmLabel={t('synthesis.remove_note')}
          onConfirm={() => apply([{ op: 'remove', key: item.key }])}
        />
      )}
    </div>
  );
}

function AddNote({
  afterKey,
  pending,
  apply,
}: {
  afterKey: number;
  pending: boolean;
  apply: ItemProps['apply'];
}) {
  const { t } = useTranslation('research');
  const [open, setOpen] = useState(false);
  if (open) {
    return (
      <EditText
        initial=""
        label={t('synthesis.new_note')}
        pending={pending}
        onCancel={() => setOpen(false)}
        onSave={(text) =>
          apply([{ op: 'add_note', after_key: afterKey, text }], () => setOpen(false))
        }
      />
    );
  }
  return (
    <button
      type="button"
      onClick={() => setOpen(true)}
      className="inline-flex w-fit items-center gap-1.5 rounded-control px-2 py-1 text-xs font-medium text-muted hover:bg-surface-2 hover:text-fg"
    >
      <Plus aria-hidden="true" className="size-3.5" />
      {t('synthesis.add_note')}
    </button>
  );
}

function EditText({
  initial,
  label,
  pending,
  onSave,
  onCancel,
}: {
  initial: string;
  label: string;
  pending: boolean;
  onSave: (text: string) => void;
  onCancel: () => void;
}) {
  const { t } = useTranslation(['research', 'common']);
  const [text, setText] = useState(initial);
  const valid = text.trim().length > 0 && text.length <= 5000;
  return (
    <form
      className="flex flex-col gap-2"
      onSubmit={(event) => {
        event.preventDefault();
        if (valid) onSave(text.trim());
      }}
    >
      <Textarea
        label={label}
        value={text}
        rows={3}
        maxLength={5000}
        autoFocus
        onChange={(event) => setText(event.target.value)}
      />
      <div className="flex justify-end gap-2">
        <Button type="button" variant="ghost" size="sm" onClick={onCancel} disabled={pending}>
          {t('common:ui.cancel')}
        </Button>
        <Button type="submit" size="sm" disabled={!valid} loading={pending}>
          {t('synthesis.save')}
        </Button>
      </div>
    </form>
  );
}
