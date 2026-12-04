import { Combine, Layers, Loader2, MoreHorizontal, Pencil, RefreshCw } from 'lucide-react';
import { useCallback, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useQueryClient } from '@tanstack/react-query';
import { SourceTypeBadge } from '@/components/research/SourceTypeBadge';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { ConfirmDialog } from '@/components/ui/ConfirmDialog';
import { Dialog } from '@/components/ui/Dialog';
import { DropdownMenu } from '@/components/ui/DropdownMenu';
import { EmptyState } from '@/components/ui/EmptyState';
import { Input } from '@/components/ui/Input';
import { ProgressBar } from '@/components/ui/ProgressBar';
import { Select } from '@/components/ui/Select';
import { Skeleton } from '@/components/ui/Skeleton';
import { useWorkspace } from '@/features/projects/workspace/ProjectWorkspace';
import type { Job } from '@/features/sources/api';
import { errorMessage } from '@/lib/api/errors';
import { formatRelative } from '@/lib/format';
import { toast, toastError } from '@/lib/toast';
import type { Theme } from './api';
import { QuoteCard } from './evidence/EvidenceBlocks';
import {
  isRunning,
  researchKeys,
  useRunThemes,
  useThemes,
  useUpdateTheme,
  useWatchedJob,
} from './queries';

/** The Themes tab (spec 5.3, F09): AI-named clusters of the project's sources. */
export function ThemesTab() {
  const { t, i18n } = useTranslation(['research', 'common']);
  const { project, canEdit } = useWorkspace();
  const client = useQueryClient();
  const themes = useThemes(project.id);
  const run = useRunThemes(project.id);
  const [confirming, setConfirming] = useState(false);

  const onDone = useCallback(
    (job: Job) => {
      void client.invalidateQueries({ queryKey: researchKeys.themes(project.id) });
      if (job.status === 'failed') toast({ tone: 'danger', title: t('themes.failed') });
    },
    [client, project.id, t],
  );
  const job = useWatchedJob(themes.data?.job, onDone);
  const running = isRunning(job);

  if (themes.isPending) return <TabSkeleton />;
  if (themes.isError) {
    return (
      <Alert tone="danger" title={t('themes.load_failed')}>
        {errorMessage(themes.error, t)}
      </Alert>
    );
  }

  const data = themes.data;
  const hasThemes = data.themes.length > 0;

  return (
    <section aria-labelledby="themes-heading" className="flex flex-col gap-5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="flex flex-col gap-1">
          <h2 id="themes-heading" className="text-lg font-semibold">
            {t('themes.title')}
          </h2>
          {hasThemes && data.generated_at && (
            <p className="text-xs text-muted">
              {t('themes.generated', {
                count: data.themes.length,
                date: formatRelative(data.generated_at, i18n.language),
              })}
            </p>
          )}
        </div>
        {canEdit && (
          <Button
            variant={hasThemes ? 'secondary' : 'primary'}
            onClick={() => setConfirming(true)}
            disabled={running}
            loading={run.isPending}
          >
            <RefreshCw aria-hidden="true" className="size-4" />
            {hasThemes ? t('themes.rerun') : t('themes.run')}
          </Button>
        )}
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
            {t('themes.running')}
          </span>
          <ProgressBar
            value={job.status === 'queued' ? undefined : job.progress}
            label={t('themes.running')}
          />
        </div>
      )}

      {!hasThemes && !running ? (
        <EmptyState
          icon={Layers}
          title={t('themes.empty_title')}
          description={t('themes.empty_body')}
        />
      ) : (
        <ul className="grid gap-4 lg:grid-cols-2">
          {data.themes.map((theme) => (
            <li key={theme.id} className="flex">
              <ThemeCard
                theme={theme}
                others={data.themes.filter((other) => other.id !== theme.id)}
                canEdit={canEdit && !running}
              />
            </li>
          ))}
        </ul>
      )}

      {data.unclustered.length > 0 && (
        <section className="flex flex-col gap-2 rounded-card border border-dashed border-border p-4">
          <h3 className="text-sm font-semibold">
            {t('themes.unclustered', { count: data.unclustered.length })}
          </h3>
          <p className="text-xs text-muted">{t('themes.unclustered_hint')}</p>
          <ul className="flex flex-col gap-1.5">
            {data.unclustered.map((source) => (
              <li key={source.id} className="flex items-center gap-2 text-sm">
                <SourceTypeBadge source={source} />
                <span className="truncate">{source.title}</span>
              </li>
            ))}
          </ul>
        </section>
      )}

      <ConfirmDialog
        open={confirming}
        onOpenChange={setConfirming}
        title={hasThemes ? t('themes.rerun_title') : t('themes.run_title')}
        description={t('themes.cost')}
        confirmLabel={hasThemes ? t('themes.rerun') : t('themes.run')}
        onConfirm={async () => {
          try {
            await run.mutateAsync();
          } catch (error) {
            toastError(error, t);
          }
        }}
      />
    </section>
  );
}

function ThemeCard({
  theme,
  others,
  canEdit,
}: {
  theme: Theme;
  others: Theme[];
  canEdit: boolean;
}) {
  const { t } = useTranslation(['research', 'sources']);
  const [renaming, setRenaming] = useState(false);
  const [merging, setMerging] = useState(false);

  return (
    <article className="flex w-full flex-col gap-4 rounded-card border border-border bg-bg p-5">
      <div className="flex items-start justify-between gap-3">
        <div className="flex min-w-0 flex-col gap-1">
          <h3 className="text-base font-semibold">{theme.name}</h3>
          {theme.description && <p className="text-sm text-muted">{theme.description}</p>}
        </div>
        {canEdit && (
          <DropdownMenu
            trigger={
              <Button
                variant="ghost"
                size="sm"
                className="px-2"
                aria-label={t('themes.actions', { name: theme.name })}
              >
                <MoreHorizontal aria-hidden="true" className="size-4" />
              </Button>
            }
            items={[
              {
                key: 'rename',
                label: t('themes.rename'),
                icon: Pencil,
                onSelect: () => setRenaming(true),
              },
              ...(others.length > 0
                ? [
                    {
                      key: 'merge',
                      label: t('themes.merge'),
                      icon: Combine,
                      onSelect: () => setMerging(true),
                    },
                  ]
                : []),
            ]}
          />
        )}
      </div>

      <div className="flex flex-col gap-2">
        <p className="text-xs font-medium text-muted">
          {t('themes.sources', { count: theme.sources.length })}
        </p>
        <ul className="flex flex-col gap-1.5">
          {theme.sources.slice(0, 5).map(({ source }) => (
            <li key={source.id} className="flex items-center gap-2 text-sm">
              <SourceTypeBadge source={source} />
              <span className="truncate">{source.title ?? t('sources:table.untitled')}</span>
            </li>
          ))}
        </ul>
        {theme.sources.length > 5 && (
          <p className="text-xs text-muted">
            {t('themes.more', { count: theme.sources.length - 5 })}
          </p>
        )}
      </div>

      {theme.quotes.length > 0 && (
        <div className="mt-auto flex flex-col gap-2">
          {theme.quotes.map((quote, index) => (
            <QuoteCard key={index} finding={quote} />
          ))}
        </div>
      )}

      {canEdit && (
        <>
          <RenameThemeDialog theme={theme} open={renaming} onOpenChange={setRenaming} />
          <MergeThemeDialog
            theme={theme}
            others={others}
            open={merging}
            onOpenChange={setMerging}
          />
        </>
      )}
    </article>
  );
}

function RenameThemeDialog({
  theme,
  open,
  onOpenChange,
}: {
  theme: Theme;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}) {
  const { t } = useTranslation(['research', 'common']);
  const { project } = useWorkspace();
  const update = useUpdateTheme(project.id);
  const [name, setName] = useState(theme.name);
  // Start from the current name each time it opens (state adjusted during render, not in an effect).
  const [wasOpen, setWasOpen] = useState(open);
  if (open !== wasOpen) {
    setWasOpen(open);
    if (open) setName(theme.name);
  }
  const valid = name.trim().length > 0 && name.trim().length <= 200;
  const formId = `rename-${theme.id}`;

  return (
    <Dialog
      open={open}
      onOpenChange={onOpenChange}
      size="sm"
      dismissible={!update.isPending}
      title={t('themes.rename_title')}
      footer={
        <>
          <Button
            variant="secondary"
            onClick={() => onOpenChange(false)}
            disabled={update.isPending}
          >
            {t('common:ui.cancel')}
          </Button>
          <Button type="submit" form={formId} disabled={!valid} loading={update.isPending}>
            {t('themes.save')}
          </Button>
        </>
      }
    >
      <form
        id={formId}
        onSubmit={(event) => {
          event.preventDefault();
          if (!valid) return;
          update.mutate(
            { themeId: theme.id, name: name.trim() },
            {
              onSuccess: () => {
                toast({ tone: 'success', title: t('themes.renamed') });
                onOpenChange(false);
              },
              onError: (error) => toastError(error, t),
            },
          );
        }}
      >
        <Input
          label={t('themes.name')}
          value={name}
          maxLength={200}
          required
          onChange={(event) => setName(event.target.value)}
        />
      </form>
    </Dialog>
  );
}

function MergeThemeDialog({
  theme,
  others,
  open,
  onOpenChange,
}: {
  theme: Theme;
  others: Theme[];
  open: boolean;
  onOpenChange: (open: boolean) => void;
}) {
  const { t } = useTranslation(['research', 'common']);
  const { project } = useWorkspace();
  const update = useUpdateTheme(project.id);
  const [other, setOther] = useState(others[0]?.id ?? '');
  const [wasOpen, setWasOpen] = useState(open);
  if (open !== wasOpen) {
    setWasOpen(open);
    if (open) setOther(others[0]?.id ?? '');
  }
  const formId = `merge-${theme.id}`;

  return (
    <Dialog
      open={open}
      onOpenChange={onOpenChange}
      dismissible={!update.isPending}
      title={t('themes.merge_title', { name: theme.name })}
      description={t('themes.merge_body')}
      footer={
        <>
          <Button
            variant="secondary"
            onClick={() => onOpenChange(false)}
            disabled={update.isPending}
          >
            {t('common:ui.cancel')}
          </Button>
          <Button type="submit" form={formId} disabled={!other} loading={update.isPending}>
            {t('themes.merge_confirm')}
          </Button>
        </>
      }
    >
      <form
        id={formId}
        onSubmit={(event) => {
          event.preventDefault();
          update.mutate(
            { themeId: theme.id, merge_with: other },
            {
              onSuccess: () => {
                toast({ tone: 'success', title: t('themes.merged') });
                onOpenChange(false);
              },
              onError: (error) => toastError(error, t),
            },
          );
        }}
      >
        <Select
          label={t('themes.merge_with')}
          value={other}
          onChange={(event) => setOther(event.target.value)}
          options={others.map((item) => ({ value: item.id, label: item.name }))}
        />
      </form>
    </Dialog>
  );
}

export function TabSkeleton() {
  return (
    <div className="grid gap-4 lg:grid-cols-2" aria-hidden="true">
      <Skeleton className="h-64" />
      <Skeleton className="h-64" />
    </div>
  );
}
