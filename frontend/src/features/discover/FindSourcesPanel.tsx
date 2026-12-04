import { useQueryClient } from '@tanstack/react-query';
import { Lightbulb, Loader2, Search, SearchX, Sparkles } from 'lucide-react';
import { useCallback, useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Checkbox } from '@/components/ui/Checkbox';
import { EmptyState } from '@/components/ui/EmptyState';
import { Input } from '@/components/ui/Input';
import { Skeleton } from '@/components/ui/Skeleton';
import { isRunning, useWatchedJob } from '@/features/research/queries';
import type { Job } from '@/features/sources/api';
import { errorMessage } from '@/lib/api/errors';
import { cn } from '@/lib/cn';
import { toast, toastError } from '@/lib/toast';
import { discoverKeys, useDiscover, useSuggestions, useSuggestQueries } from './queries';
import { WorkCard } from './WorkCard';

const PER_PAGE = 20;

export interface FindSourcesPanelProps {
  /** Rank against this project and add to it; without one, search only. */
  projectId?: string | undefined;
  canEdit?: boolean;
}

/**
 * Find sources (spec 5.3, F16 + F21): suggested searches from the research
 * question and themes, then real papers from OpenAlex and Semantic Scholar.
 * The search lives in the URL (?q=, ?oa=1, ?page=) so it survives a reload.
 */
export function FindSourcesPanel({ projectId, canEdit = false }: FindSourcesPanelProps) {
  const { t } = useTranslation(['discover', 'common']);
  const [params, setParams] = useSearchParams();
  const q = params.get('q') ?? '';
  const openAccess = params.get('oa') === '1';
  const page = Math.min(5, Math.max(1, Number(params.get('page')) || 1));
  const [draft, setDraft] = useState(q);

  const results = useDiscover({ q, project_id: projectId, open_access: openAccess, page });
  const pages = Math.min(5, Math.max(1, Math.ceil((results.data?.total ?? 0) / PER_PAGE)));

  const go = (next: { q?: string; oa?: boolean; page?: number }) => {
    const query = next.q ?? q;
    const search: Record<string, string> = {};
    if (query) search.q = query;
    if (next.oa ?? openAccess) search.oa = '1';
    if ((next.page ?? 1) > 1) search.page = String(next.page);
    setParams(search, { replace: true });
  };

  const submit = (event: FormEvent) => {
    event.preventDefault();
    const next = draft.trim();
    if (next.length >= 2) go({ q: next });
  };

  const runQuery = (query: string) => {
    setDraft(query);
    go({ q: query });
  };

  return (
    <div className="flex flex-col gap-5">
      {projectId && <Suggestions projectId={projectId} canEdit={canEdit} onRun={runQuery} />}

      <form role="search" onSubmit={submit} className="flex flex-col gap-3">
        <div className="flex flex-col gap-2 sm:flex-row sm:items-end">
          <Input
            label={t('search.label')}
            hideLabel
            type="search"
            placeholder={t('search.placeholder')}
            value={draft}
            onChange={(event) => setDraft(event.target.value)}
            className="sm:flex-1"
          />
          <Button type="submit" disabled={draft.trim().length < 2}>
            <Search aria-hidden="true" className="size-4" />
            {t('search.submit')}
          </Button>
        </div>
        <Checkbox
          label={t('search.open_access')}
          checked={openAccess}
          onChange={(event) => go({ oa: event.target.checked })}
        />
      </form>

      {q.length < 2 ? (
        <EmptyState
          icon={Search}
          title={t('search.idle_title')}
          description={t('search.idle_body')}
        />
      ) : results.isPending ? (
        <div className="flex flex-col gap-3" aria-hidden="true">
          {Array.from({ length: 4 }, (_, index) => (
            <Skeleton key={index} className="h-28" />
          ))}
        </div>
      ) : results.isError ? (
        <Alert tone="danger" title={t('search.failed')}>
          {errorMessage(results.error, t)}{' '}
          <button
            type="button"
            className="font-medium underline"
            onClick={() => void results.refetch()}
          >
            {t('common:actions.retry')}
          </button>
        </Alert>
      ) : results.data.items.length === 0 ? (
        <EmptyState
          icon={SearchX}
          title={t('search.none_title', { query: q })}
          description={t('search.none_body')}
        />
      ) : (
        <>
          <p className="text-xs text-muted" aria-live="polite">
            {t('search.count', { count: results.data.total })}
          </p>
          <ul
            aria-label={t('search.results_label')}
            className={cn('flex flex-col gap-3', results.isPlaceholderData && 'opacity-60')}
          >
            {results.data.items.map((work, index) => (
              <WorkCard
                key={work.openalex_id ?? work.doi ?? index}
                work={work}
                projectId={projectId}
                canAdd={canEdit}
              />
            ))}
          </ul>
          {pages > 1 && (
            <nav
              aria-label={t('search.pages')}
              className="flex items-center justify-between gap-3 text-sm"
            >
              <Button
                variant="secondary"
                size="sm"
                disabled={page <= 1}
                onClick={() => go({ page: page - 1 })}
              >
                {t('search.previous')}
              </Button>
              <span className="text-muted">{t('search.page', { page, pages })}</span>
              <Button
                variant="secondary"
                size="sm"
                disabled={page >= pages}
                onClick={() => go({ page: page + 1 })}
              >
                {t('search.next')}
              </Button>
            </nav>
          )}
        </>
      )}
    </div>
  );
}

/** The AI's suggested searches (F21): editable before running, never papers. */
function Suggestions({
  projectId,
  canEdit,
  onRun,
}: {
  projectId: string;
  canEdit: boolean;
  onRun: (query: string) => void;
}) {
  const { t } = useTranslation(['discover', 'common']);
  const client = useQueryClient();
  const suggestions = useSuggestions(projectId);
  const suggest = useSuggestQueries(projectId);

  const onDone = useCallback(
    (job: Job) => {
      void client.invalidateQueries({ queryKey: discoverKeys.suggestions(projectId) });
      if (job.status === 'failed') toast({ tone: 'danger', title: t('suggest.failed') });
    },
    [client, projectId, t],
  );
  const job = useWatchedJob(suggestions.data?.job, onDone);
  const running = isRunning(job);
  const queries = suggestions.data?.queries ?? [];

  return (
    <section
      aria-labelledby="suggest-heading"
      className="flex flex-col gap-3 rounded-card border border-border bg-surface p-4"
    >
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="flex flex-col gap-0.5">
          <h2
            id="suggest-heading"
            className="inline-flex items-center gap-1.5 text-sm font-semibold"
          >
            <Lightbulb aria-hidden="true" className="size-4 text-primary" />
            {t('suggest.title')}
          </h2>
          <p className="text-xs text-muted">{t('suggest.hint')}</p>
        </div>
        {canEdit && (
          <Button
            size="sm"
            variant="secondary"
            onClick={() => suggest.mutate(undefined, { onError: (error) => toastError(error, t) })}
            loading={suggest.isPending}
            disabled={running}
          >
            <Sparkles aria-hidden="true" className="size-4" />
            {queries.length > 0 ? t('suggest.refresh') : t('suggest.run')}
          </Button>
        )}
      </div>
      {running ? (
        <p role="status" className="inline-flex items-center gap-2 text-sm text-muted">
          <Loader2 aria-hidden="true" className="size-4 animate-spin motion-reduce:animate-none" />
          {t('suggest.running')}
        </p>
      ) : queries.length === 0 ? (
        <p className="text-sm text-muted">
          {canEdit ? t('suggest.empty') : t('suggest.empty_viewer')}
        </p>
      ) : (
        <ul aria-label={t('suggest.title')} className="flex flex-wrap gap-2">
          {queries.map((query) => (
            <li key={query}>
              <button
                type="button"
                onClick={() => onRun(query)}
                className="inline-flex items-center gap-1.5 rounded-full border border-border bg-bg px-3 py-1.5 text-sm text-fg transition-colors hover:border-primary hover:text-primary"
              >
                <Search aria-hidden="true" className="size-3.5" />
                {query}
              </button>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}
