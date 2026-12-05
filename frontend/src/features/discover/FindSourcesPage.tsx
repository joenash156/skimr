import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Select } from '@/components/ui/Select';
import { useProjects } from '@/features/projects/queries';
import { FindSourcesPanel } from './FindSourcesPanel';

/**
 * Find sources from the sidebar (spec 5.3). Picking a project ranks results
 * against its research question and lets you add them there.
 */
export function FindSourcesPage() {
  const { t } = useTranslation('discover');
  const [params, setParams] = useSearchParams();
  const projects = useProjects({ page: 1, per_page: 100, status: 'active', sort: 'updated' });
  const editable = (projects.data?.items ?? []).filter((project) => project.role !== 'viewer');
  const projectId = editable.some((project) => project.id === params.get('project'))
    ? (params.get('project') ?? undefined)
    : undefined;

  return (
    <div className="flex flex-col gap-6">
      <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div className="flex flex-col gap-1">
          <h1 className="text-2xl">{t('title')}</h1>
          <p className="text-sm text-muted">{t('page_description')}</p>
        </div>
        {editable.length > 0 && (
          <Select
            label={t('project_label')}
            value={projectId ?? ''}
            onChange={(event) => {
              const next = new URLSearchParams(params);
              if (event.target.value) next.set('project', event.target.value);
              else next.delete('project');
              setParams(next, { replace: true });
            }}
            options={[
              { value: '', label: t('project_none') },
              ...editable.map((project) => ({ value: project.id, label: project.title })),
            ]}
            className="sm:w-72"
          />
        )}
      </div>
      <FindSourcesPanel
        key={projectId ?? 'none'}
        projectId={projectId}
        canEdit={Boolean(projectId)}
      />
    </div>
  );
}
