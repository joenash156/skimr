import { Search, SearchX } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { SourceTypeBadge } from '@/components/research/SourceTypeBadge';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { EmptyState } from '@/components/ui/EmptyState';
import { Input } from '@/components/ui/Input';
import { Skeleton } from '@/components/ui/Skeleton';
import { useWorkspace } from '@/features/projects/workspace/ProjectWorkspace';
import { errorMessage } from '@/lib/api/errors';
import type { SearchResult } from './api';
import { SourceChip } from './evidence/EvidenceBlocks';
import { useSearch } from './queries';

/**
 * Splits text into plain and highlighted parts from [start, end) ranges.
 * Rendered as text nodes and <mark>, never as HTML (brief B3 task 1).
 */
export function highlightParts(text: string, ranges: readonly (readonly number[])[]) {
  const sorted = ranges
    .map(([start = 0, end = 0]) => [Math.max(0, start), Math.min(text.length, end)] as const)
    .filter(([start, end]) => end > start)
    .sort((a, b) => a[0] - b[0]);
  const parts: { text: string; marked: boolean }[] = [];
  let cursor = 0;
  for (const [start, end] of sorted) {
    if (start < cursor) continue; // overlapping range
    if (start > cursor) parts.push({ text: text.slice(cursor, start), marked: false });
    parts.push({ text: text.slice(start, end), marked: true });
    cursor = end;
  }
  if (cursor < text.length) parts.push({ text: text.slice(cursor), marked: false });
  return parts;
}

/** The Search tab (spec 5.3, F08): plain-language questions over every ready source. */
export function SearchTab() {
  const { t } = useTranslation(['research', 'common']);
  const { project } = useWorkspace();
  const [params, setParams] = useSearchParams();
  const q = params.get('q') ?? '';
  const [draft, setDraft] = useState(q);
  const results = useSearch(project.id, q);

  const submit = (event: FormEvent) => {
    event.preventDefault();
    const next = draft.trim();
    setParams(next ? { q: next } : {}, { replace: true });
  };

  return (
    <section aria-labelledby="search-heading" className="flex flex-col gap-5">
      <h2 id="search-heading" className="sr-only">
        {t('search.title')}
      </h2>
      <form
        role="search"
        onSubmit={submit}
        className="flex flex-col gap-2 sm:flex-row sm:items-end"
      >
        <Input
          label={t('search.label')}
          hideLabel
          type="search"
          placeholder={t('search.placeholder')}
          value={draft}
          minLength={2}
          maxLength={300}
          onChange={(event) => setDraft(event.target.value)}
          className="sm:flex-1"
        />
        <Button type="submit" disabled={draft.trim().length < 2}>
          <Search aria-hidden="true" className="size-4" />
          {t('search.submit')}
        </Button>
      </form>

      {q.length < 2 ? (
        <EmptyState
          icon={Search}
          title={t('search.idle_title')}
          description={t('search.idle_body')}
        />
      ) : results.isPending ? (
        <div className="flex flex-col gap-3" aria-hidden="true">
          {Array.from({ length: 3 }, (_, index) => (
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
      ) : results.data.length === 0 ? (
        <EmptyState
          icon={SearchX}
          title={t('search.none_title', { query: q })}
          description={t('search.none_body')}
        />
      ) : (
        <ol
          aria-label={t('search.results', { count: results.data.length })}
          className="flex flex-col gap-3"
        >
          {results.data.map((result, index) => (
            <ResultCard key={`${result.source.id}-${index}`} result={result} />
          ))}
        </ol>
      )}
    </section>
  );
}

function ResultCard({ result }: { result: SearchResult }) {
  const { t } = useTranslation(['research', 'sources']);
  const percent = Math.round(result.score * 100);
  return (
    <li className="flex flex-col gap-3 rounded-card border border-border bg-bg p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="flex min-w-0 items-center gap-2">
          <SourceTypeBadge source={result.source} />
          <span className="truncate text-sm font-medium">
            {result.source.title ?? t('sources:table.untitled')}
          </span>
        </div>
        <span className="flex items-center gap-2 text-xs text-muted" title={t('search.relevance')}>
          <span className="h-1.5 w-14 overflow-hidden rounded-full bg-surface-2" aria-hidden="true">
            <span
              className="block h-full rounded-full bg-primary"
              style={{ width: `${percent}%` }}
            />
          </span>
          <span className="tabular-nums">{t('search.score', { percent })}</span>
        </span>
      </div>
      <p className="text-sm leading-relaxed text-fg">
        {highlightParts(result.text, result.highlights).map((part, index) =>
          part.marked ? (
            <mark key={index} className="rounded-[2px] bg-primary-subtle px-0.5 text-fg">
              {part.text}
            </mark>
          ) : (
            <span key={index}>{part.text}</span>
          ),
        )}
      </p>
      <div className="flex flex-wrap items-center gap-2 text-xs text-muted">
        <SourceChip
          evidence={{
            source: result.source,
            quote: result.text,
            page: result.page,
            section_kind: result.section_kind,
          }}
        />
        {result.section_kind && (
          <span>{t(`sections.${result.section_kind}`, { defaultValue: result.section_kind })}</span>
        )}
      </div>
    </li>
  );
}
