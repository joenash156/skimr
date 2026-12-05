import { BookOpen, ClipboardPaste, FileText, Globe, Newspaper, ScrollText } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/Badge';
import type { Source } from '@/features/sources/api';

type Kind =
  | 'journal_article'
  | 'book'
  | 'chapter'
  | 'report'
  | 'web_page'
  | 'thesis'
  | 'other'
  | 'text'
  | 'abstract_only';

const ICONS: Record<Kind, LucideIcon> = {
  journal_article: Newspaper,
  book: BookOpen,
  chapter: BookOpen,
  report: FileText,
  web_page: Globe,
  thesis: ScrollText,
  other: FileText,
  text: ClipboardPaste,
  abstract_only: FileText,
};

/** What a source is, for its badge: pasted text and abstract-only win over the work type. */
export function sourceKind(source: Pick<Source, 'source_type' | 'work_type' | 'status'>): Kind {
  if (source.source_type === 'text') return 'text';
  if (source.status === 'abstract_only') return 'abstract_only';
  return source.work_type;
}

/**
 * The type badge every source carries (spec 5.3), so a blog post is never
 * mistaken for a journal article. Web pages are marked "not peer-reviewed"
 * by their warning tone.
 */
export function SourceTypeBadge({
  source,
}: {
  source: Pick<Source, 'source_type' | 'work_type' | 'status'>;
}) {
  const { t } = useTranslation('sources');
  const kind = sourceKind(source);
  const Icon = ICONS[kind];
  return (
    <Badge
      tone={kind === 'web_page' || kind === 'abstract_only' ? 'warning' : 'neutral'}
      className="whitespace-nowrap"
    >
      <Icon aria-hidden="true" className="size-3.5" />
      {t(`type.${kind}`)}
    </Badge>
  );
}
