import { FileText, Quote, Sparkles, TriangleAlert } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import type { Finding, SourceRef } from '../api';
import { useEvidencePanel, type Evidence } from './EvidencePanel';

/** "Mensah et al. 2024 · p. 6", the short citation on a chip. */
export function shortCitation(
  source: SourceRef,
  page: number | null,
  labels: { untitled: string; page: (page: number) => string },
): string {
  const who = source.first_author
    ? `${source.first_author}${(source.author_count ?? 0) > 1 ? ' et al.' : ''}`
    : (source.title ?? labels.untitled);
  const when = source.year ? ` ${source.year}` : '';
  return page !== null ? `${who}${when} · ${labels.page(page)}` : `${who}${when}`;
}

/**
 * The "Source" chip of the evidence rule (spec 2): who said it, and where.
 * Opens the side panel with the verbatim passage.
 */
export function SourceChip({ evidence, className }: { evidence: Evidence; className?: string }) {
  const { t } = useTranslation(['research', 'sources']);
  const panel = useEvidencePanel();
  const label = shortCitation(evidence.source, evidence.page, {
    untitled: t('sources:table.untitled'),
    page: (page) => t('evidence.page_short', { page }),
  });
  return (
    <button
      type="button"
      onClick={() => panel.open(evidence)}
      aria-label={t('evidence.open', { citation: label })}
      className={cn(
        'inline-flex max-w-full items-center gap-1 rounded-full border border-border bg-surface px-2 py-0.5 align-middle text-xs text-muted transition-colors hover:border-muted hover:text-fg',
        className,
      )}
    >
      <FileText aria-hidden="true" className="size-3 shrink-0" />
      <span className="truncate">{label}</span>
    </button>
  );
}

export function findingEvidence(finding: Finding): Evidence {
  return {
    source: finding.source,
    quote: finding.quote,
    page: finding.page,
    section_kind: finding.section_kind,
    statement: finding.text,
    needs_review: finding.needs_review,
  };
}

/** A finding: plain text taken from a source, with its chip (spec 2). */
export function FindingBlock({
  finding,
  id,
  number,
}: {
  finding: Finding;
  id?: string;
  number?: number;
}) {
  const { t } = useTranslation('research');
  return (
    <div id={id} className="group flex scroll-mt-24 gap-3">
      {number !== undefined && (
        <span className="mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full bg-surface-2 text-[0.6875rem] font-semibold text-muted tabular-nums">
          {number}
        </span>
      )}
      <div className="flex min-w-0 flex-col gap-1.5">
        <p className="text-sm leading-relaxed text-fg">
          {finding.text} <SourceChip evidence={findingEvidence(finding)} />
        </p>
        {finding.needs_review && (
          <p className="inline-flex items-center gap-1 text-xs font-medium text-warning">
            <TriangleAlert aria-hidden="true" className="size-3.5" />
            {t('evidence.needs_review')}
          </p>
        )}
      </div>
    </div>
  );
}

/**
 * An AI interpretation (spec 2, 14.5): 1 px primary border, primary-subtle
 * background and a labelled icon, so it can never be mistaken for a finding.
 * Lists the findings it rests on.
 */
export function InterpretationBlock({
  text,
  supports,
}: {
  text: string;
  /** The findings it rests on, with the number shown beside each and its anchor id. */
  supports: { number: number; anchor: string; finding: Finding }[];
}) {
  const { t } = useTranslation('research');
  return (
    <aside
      aria-label={t('interpretation.label')}
      className="flex flex-col gap-2 rounded-card border border-primary bg-primary-subtle px-4 py-3"
    >
      <p className="inline-flex items-center gap-1.5 text-xs font-semibold tracking-wide text-primary uppercase">
        <Sparkles aria-hidden="true" className="size-3.5" />
        {t('interpretation.label')}
      </p>
      <p className="text-sm leading-relaxed text-fg">{text}</p>
      {supports.length > 0 && (
        <div className="flex flex-wrap items-center gap-1.5 text-xs text-muted">
          <span>{t('interpretation.supported_by')}</span>
          {supports.map(({ number, anchor, finding }) => (
            <a
              key={anchor}
              href={`#${anchor}`}
              title={finding.text}
              className="inline-flex size-5 items-center justify-center rounded-full border border-primary/40 bg-bg font-semibold text-primary tabular-nums hover:bg-primary hover:text-primary-fg"
            >
              {number}
            </a>
          ))}
        </div>
      )}
    </aside>
  );
}

/** A quote card for theme previews. */
export function QuoteCard({ finding }: { finding: Finding }) {
  return (
    <figure className="flex flex-col gap-2 rounded-control border border-border bg-surface px-3 py-2.5">
      <blockquote className="flex gap-2 text-sm leading-relaxed text-fg">
        <Quote aria-hidden="true" className="mt-0.5 size-3.5 shrink-0 text-muted" />
        <span className="line-clamp-4">{finding.quote}</span>
      </blockquote>
      <figcaption>
        <SourceChip evidence={findingEvidence(finding)} />
      </figcaption>
    </figure>
  );
}
