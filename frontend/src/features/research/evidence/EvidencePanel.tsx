import * as RadixDialog from '@radix-ui/react-dialog';
import { ExternalLink, FileText, X } from 'lucide-react';
import { createContext, useCallback, useContext, useMemo, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { SourceTypeBadge } from '@/components/research/SourceTypeBadge';
import { Button } from '@/components/ui/Button';
import { listSourceFiles } from '@/features/sources/api';
import { toastError } from '@/lib/toast';
import type { SourceRef } from '../api';

/** What a chip opens: one passage of one source. */
export interface Evidence {
  source: SourceRef;
  quote: string;
  page: number | null;
  section_kind?: string | null;
  /** The statement drawn from it, when there is one. */
  statement?: string | null;
  needs_review?: boolean;
}

interface EvidencePanelControls {
  open: (evidence: Evidence) => void;
}

const EvidenceContext = createContext<EvidencePanelControls | null>(null);

export function useEvidencePanel(): EvidencePanelControls {
  const controls = useContext(EvidenceContext);
  if (!controls) throw new Error('useEvidencePanel needs <EvidencePanelProvider>.');
  return controls;
}

/**
 * The side panel a SourceChip opens (brief B3 task 4): the full quote with
 * its source, page and section, and "View original" (a signed download link).
 * One panel per project workspace; focus returns to the chip on close.
 */
export function EvidencePanelProvider({
  projectId,
  children,
}: {
  projectId: string;
  children: ReactNode;
}) {
  const [evidence, setEvidence] = useState<Evidence | null>(null);
  const [open, setOpen] = useState(false);
  const show = useCallback((next: Evidence) => {
    setEvidence(next);
    setOpen(true);
  }, []);
  const controls = useMemo(() => ({ open: show }), [show]);

  return (
    <EvidenceContext.Provider value={controls}>
      {children}
      <RadixDialog.Root open={open} onOpenChange={setOpen}>
        <RadixDialog.Portal>
          <RadixDialog.Overlay className="fixed inset-0 z-50 bg-black/30 data-[state=closed]:animate-fade-out data-[state=open]:animate-fade-in" />
          <RadixDialog.Content
            aria-describedby={undefined}
            className="fixed inset-y-0 end-0 z-50 flex w-full max-w-md flex-col border-s border-border bg-bg text-fg shadow-popover outline-none data-[state=closed]:animate-fade-out data-[state=open]:animate-slide-in"
          >
            {evidence && <PanelBody projectId={projectId} evidence={evidence} />}
          </RadixDialog.Content>
        </RadixDialog.Portal>
      </RadixDialog.Root>
    </EvidenceContext.Provider>
  );
}

function PanelBody({ projectId, evidence }: { projectId: string; evidence: Evidence }) {
  const { t } = useTranslation(['research', 'sources', 'common']);
  const { source } = evidence;
  const title = source.title ?? t('sources:table.untitled');
  const canOpen = source.source_type === 'pdf' || source.source_type === 'images';

  const viewOriginal = async () => {
    const tab = window.open('', '_blank');
    try {
      const files = await listSourceFiles(projectId, source.id);
      const file = files.find((item) => item.ordinal === evidence.page) ?? files[0];
      if (!file) throw new Error('no file');
      if (tab) {
        tab.opener = null;
        tab.location.href = file.url;
      }
    } catch (error) {
      tab?.close();
      toastError(error, t, t('sources:open_failed'));
    }
  };

  return (
    <>
      <div className="flex items-start justify-between gap-3 border-b border-border px-5 py-4">
        <div className="flex min-w-0 flex-col gap-2">
          <RadixDialog.Title className="text-base leading-snug font-semibold">
            {title}
          </RadixDialog.Title>
          <div className="flex flex-wrap items-center gap-2 text-xs text-muted">
            <SourceTypeBadge source={source} />
            {source.first_author && (
              <span>
                {source.first_author}
                {(source.author_count ?? 0) > 1 && ' et al.'}
                {source.year ? `, ${source.year}` : ''}
              </span>
            )}
          </div>
        </div>
        <RadixDialog.Close
          aria-label={t('common:ui.close')}
          className="flex size-9 shrink-0 items-center justify-center rounded-full text-muted hover:bg-surface-2 hover:text-fg"
        >
          <X aria-hidden="true" className="size-4" />
        </RadixDialog.Close>
      </div>

      <div className="flex flex-1 flex-col gap-5 overflow-y-auto px-5 py-5">
        {evidence.statement && (
          <section className="flex flex-col gap-1.5">
            <h3 className="text-xs font-semibold tracking-wide text-muted uppercase">
              {t('evidence.statement')}
            </h3>
            <p className="text-sm">{evidence.statement}</p>
          </section>
        )}
        <section className="flex flex-col gap-1.5">
          <h3 className="text-xs font-semibold tracking-wide text-muted uppercase">
            {t('evidence.quote')}
          </h3>
          <blockquote className="border-s-2 border-primary bg-surface py-3 ps-4 pe-3 text-sm leading-relaxed">
            “{evidence.quote}”
          </blockquote>
          <p className="flex flex-wrap gap-x-3 text-xs text-muted">
            {evidence.page !== null && <span>{t('evidence.page', { page: evidence.page })}</span>}
            {evidence.section_kind && (
              <span>
                {t('evidence.section', {
                  section: t(`sections.${evidence.section_kind}`, {
                    defaultValue: evidence.section_kind,
                  }),
                })}
              </span>
            )}
          </p>
          {evidence.needs_review && (
            <p className="text-xs font-medium text-warning">{t('evidence.needs_review')}</p>
          )}
        </section>
        <p className="text-xs text-muted">{t('evidence.verbatim_note')}</p>
      </div>

      {canOpen && (
        <div className="border-t border-border px-5 py-4">
          <Button variant="secondary" fullWidth onClick={() => void viewOriginal()}>
            <FileText aria-hidden="true" className="size-4" />
            {t('evidence.view_original')}
            <ExternalLink aria-hidden="true" className="size-3.5 opacity-70" />
          </Button>
        </div>
      )}
    </>
  );
}
