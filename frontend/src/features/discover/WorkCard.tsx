import { Check, ExternalLink, LockOpen, Plus, Quote } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/Badge';
import { Button } from '@/components/ui/Button';
import { toast, toastError } from '@/lib/toast';
import type { Work } from './api';
import { useAddWork } from './queries';

export interface WorkCardProps {
  work: Work;
  /** Where "Add" puts it; no button without a project (or for viewers). */
  projectId?: string | undefined;
  canAdd?: boolean;
}

/**
 * One paper from OpenAlex / Semantic Scholar (spec 5.3, F16): every result is a
 * real record, shown with its venue, citations and open-access state.
 */
export function WorkCard({ work, projectId, canAdd = false }: WorkCardProps) {
  const { t, i18n } = useTranslation('discover');
  const add = useAddWork(projectId ?? '');
  const [added, setAdded] = useState(false);
  const [expanded, setExpanded] = useState(false);
  const inProject = work.in_project || added;
  const authors =
    work.authors.length > 3
      ? t('work.authors_more', { names: work.authors.slice(0, 3).join(', ') })
      : work.authors.join(', ');
  const citations = new Intl.NumberFormat(i18n.language).format(work.cited_by_count);

  const onAdd = () => {
    if (!work.openalex_id) return;
    add.mutate(work.openalex_id, {
      onSuccess: () => {
        setAdded(true);
        toast({
          tone: 'success',
          title: t(work.open_access ? 'work.added_pdf' : 'work.added_abstract'),
        });
      },
      onError: (error) => toastError(error, t),
    });
  };

  return (
    <li className="flex flex-col gap-2.5 rounded-card border border-border bg-bg p-4">
      <div className="flex items-start justify-between gap-3">
        <div className="flex min-w-0 flex-col gap-1">
          <h3 className="text-sm leading-snug font-semibold text-fg">
            {work.url ? (
              <a
                href={work.url}
                target="_blank"
                rel="noreferrer noopener"
                className="hover:underline"
              >
                {work.title}
                <ExternalLink
                  aria-hidden="true"
                  className="ms-1 inline size-3 align-baseline text-muted"
                />
              </a>
            ) : (
              work.title
            )}
          </h3>
          <p className="text-xs text-muted">
            {[authors, work.year, work.venue].filter(Boolean).join(' · ')}
          </p>
        </div>
        {projectId && canAdd && (
          <div className="shrink-0">
            {inProject ? (
              <Badge tone="success">
                <Check aria-hidden="true" className="size-3.5" />
                {t('work.in_project')}
              </Badge>
            ) : (
              <Button
                size="sm"
                variant="secondary"
                onClick={onAdd}
                loading={add.isPending}
                disabled={!work.openalex_id}
              >
                <Plus aria-hidden="true" className="size-4" />
                {t('work.add')}
                <span className="sr-only">: {work.title}</span>
              </Button>
            )}
          </div>
        )}
      </div>

      <div className="flex flex-wrap items-center gap-2 text-xs text-muted">
        {work.open_access ? (
          <Badge tone="success">
            <LockOpen aria-hidden="true" className="size-3.5" />
            {t('work.open_access')}
          </Badge>
        ) : (
          <Badge>{t('work.abstract_only')}</Badge>
        )}
        <span className="inline-flex items-center gap-1">
          <Quote aria-hidden="true" className="size-3.5" />
          {t('work.citations', { count: work.cited_by_count, formatted: citations })}
        </span>
        {work.relevance !== null && (
          <span>{t('work.relevance', { percent: Math.round(work.relevance * 100) })}</span>
        )}
        {inProject && !canAdd && <Badge tone="success">{t('work.in_project')}</Badge>}
      </div>

      {work.abstract && (
        <div className="text-sm text-muted">
          <p className={expanded ? '' : 'line-clamp-2'}>{work.abstract}</p>
          <button
            type="button"
            onClick={() => setExpanded((value) => !value)}
            aria-expanded={expanded}
            className="mt-1 text-xs font-medium text-primary hover:underline"
          >
            {expanded ? t('work.less') : t('work.more')}
          </button>
        </div>
      )}
      {!work.open_access && projectId && canAdd && !inProject && (
        <p className="text-xs text-muted">{t('work.library_note')}</p>
      )}
    </li>
  );
}
