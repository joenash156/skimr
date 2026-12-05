import { Users } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { EmptyState } from '@/components/ui/EmptyState';
import { Skeleton } from '@/components/ui/Skeleton';
import { ProjectCard } from '@/features/projects/ProjectCard';
import { useProjects } from '@/features/projects/queries';
import { errorMessage } from '@/lib/api/errors';
import { useSearchParams } from 'react-router';

const PER_PAGE = 12;

/** Shared with me (spec 5.3, F18): projects other people invited you to. */
export function SharedPage() {
  const { t } = useTranslation(['sharing', 'projects', 'common']);
  const [params, setParams] = useSearchParams();
  const page = Math.max(1, Number(params.get('page')) || 1);
  const projects = useProjects({ scope: 'shared', page, per_page: PER_PAGE });
  const items = projects.data?.items ?? [];
  const pages = Math.max(1, Math.ceil((projects.data?.meta.total ?? 0) / PER_PAGE));

  const goTo = (next: number) =>
    setParams((current) => {
      const updated = new URLSearchParams(current);
      if (next === 1) updated.delete('page');
      else updated.set('page', String(next));
      return updated;
    });

  return (
    <div className="flex flex-col gap-6">
      <div className="flex flex-col gap-1">
        <h1 className="text-2xl">{t('shared.title')}</h1>
        <p className="text-sm text-muted">{t('shared.description')}</p>
      </div>

      {projects.isPending ? (
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
          {Array.from({ length: 3 }, (_, index) => (
            <Skeleton key={index} className="h-40 w-full" />
          ))}
        </div>
      ) : projects.isError ? (
        <Alert tone="danger">{errorMessage(projects.error, t)}</Alert>
      ) : items.length === 0 ? (
        <EmptyState
          icon={Users}
          title={t('shared.empty_title')}
          description={t('shared.empty_body')}
        />
      ) : (
        <>
          <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            {items.map((project) => (
              <ProjectCard key={project.id} project={project} />
            ))}
          </div>
          {pages > 1 && (
            <nav aria-label={t('shared.pages')} className="flex items-center justify-center gap-3">
              <Button
                variant="secondary"
                size="sm"
                disabled={page <= 1}
                onClick={() => goTo(page - 1)}
              >
                {t('projects:list.previous')}
              </Button>
              <span className="text-sm text-muted">
                {t('projects:list.page_status', { page, pages })}
              </span>
              <Button
                variant="secondary"
                size="sm"
                disabled={page >= pages}
                onClick={() => goTo(page + 1)}
              >
                {t('projects:list.next')}
              </Button>
            </nav>
          )}
        </>
      )}
    </div>
  );
}
