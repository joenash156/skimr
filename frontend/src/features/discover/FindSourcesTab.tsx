import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/features/projects/workspace/ProjectWorkspace';
import { FindSourcesPanel } from './FindSourcesPanel';

/** The Find sources tab of a project (spec 5.3): ranked against its research question. */
export function FindSourcesTab() {
  const { t } = useTranslation('discover');
  const { project, canEdit } = useWorkspace();
  return (
    <section aria-labelledby="find-heading" className="flex flex-col gap-4">
      <h2 id="find-heading" className="text-lg font-semibold">
        {t('title')}
      </h2>
      <FindSourcesPanel projectId={project.id} canEdit={canEdit} />
    </section>
  );
}
