import { BookMarked } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Alert } from '@/components/ui/Alert';
import { Dialog } from '@/components/ui/Dialog';
import { EmptyState } from '@/components/ui/EmptyState';
import { Skeleton } from '@/components/ui/Skeleton';
import { Tabs } from '@/components/ui/Tabs';
import { errorMessage } from '@/lib/api/errors';
import { useChase } from './queries';
import { WorkCard } from './WorkCard';

type Kind = 'references' | 'cited-by';

export interface CitationChaseDialogProps {
  projectId: string;
  sourceId: string;
  title: string;
  canEdit: boolean;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}

/**
 * Citation chasing (spec 5.3, F21): "References" lists what this source cites,
 * "Cited by" lists newer work that cites it. Both come from OpenAlex, no AI.
 */
export function CitationChaseDialog({
  projectId,
  sourceId,
  title,
  canEdit,
  open,
  onOpenChange,
}: CitationChaseDialogProps) {
  const { t } = useTranslation('discover');
  const [kind, setKind] = useState<Kind>('references');
  return (
    <Dialog
      open={open}
      onOpenChange={onOpenChange}
      size="lg"
      title={t('chase.title')}
      description={title}
    >
      <Tabs
        label={t('chase.tabs_label')}
        value={kind}
        onValueChange={(value) => setKind(value as Kind)}
        items={[
          {
            value: 'references',
            label: t('chase.references'),
            content: (
              <ChaseList
                projectId={projectId}
                sourceId={sourceId}
                kind="references"
                canEdit={canEdit}
                active={open && kind === 'references'}
              />
            ),
          },
          {
            value: 'cited-by',
            label: t('chase.cited_by'),
            content: (
              <ChaseList
                projectId={projectId}
                sourceId={sourceId}
                kind="cited-by"
                canEdit={canEdit}
                active={open && kind === 'cited-by'}
              />
            ),
          },
        ]}
      />
    </Dialog>
  );
}

function ChaseList({
  projectId,
  sourceId,
  kind,
  canEdit,
  active,
}: {
  projectId: string;
  sourceId: string;
  kind: Kind;
  canEdit: boolean;
  active: boolean;
}) {
  const { t } = useTranslation(['discover', 'common']);
  const works = useChase(projectId, sourceId, kind, active);

  if (works.isPending) {
    return (
      <div className="flex flex-col gap-3 pt-4" aria-hidden="true">
        <Skeleton className="h-24" />
        <Skeleton className="h-24" />
      </div>
    );
  }
  if (works.isError) {
    return (
      <div className="pt-4">
        <Alert tone="danger">{errorMessage(works.error, t)}</Alert>
      </div>
    );
  }
  if (works.data.length === 0) {
    return (
      <div className="pt-4">
        <EmptyState
          icon={BookMarked}
          title={kind === 'references' ? t('chase.no_references') : t('chase.no_cited_by')}
          description={t('chase.empty_hint')}
        />
      </div>
    );
  }
  return (
    <ul className="flex flex-col gap-3 pt-4">
      {works.data.map((work, index) => (
        <WorkCard
          key={work.openalex_id ?? index}
          work={work}
          projectId={projectId}
          canAdd={canEdit}
        />
      ))}
    </ul>
  );
}
