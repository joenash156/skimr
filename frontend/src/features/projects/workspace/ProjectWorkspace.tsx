import { ArrowLeft, FolderX, Loader2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, NavLink, Outlet, useLocation, useOutletContext, useParams } from 'react-router';
import { Alert } from '@/components/ui/Alert';
import { Badge } from '@/components/ui/Badge';
import { Button } from '@/components/ui/Button';
import { EmptyState } from '@/components/ui/EmptyState';
import { Skeleton } from '@/components/ui/Skeleton';
import { EvidencePanelProvider } from '@/features/research/evidence/EvidencePanel';
import { useAiWarmup } from '@/features/sources/queries';
import { normalizeError } from '@/lib/api/errors';
import { cn } from '@/lib/cn';
import { toast, toastError } from '@/lib/toast';
import type { Project } from '../api';
import { ProjectActions } from '../ProjectActions';
import { useProject, useUpdateProject } from '../queries';

/** The workspace tabs, in spec 5.3 order. Each has its own URL: /app/projects/{id}/{tab}. */
export const WORKSPACE_TABS = [
  'sources',
  'find',
  'search',
  'themes',
  'methods',
  'synthesis',
  'citations',
  'gaps',
  'export',
  'sharing',
] as const;
export type WorkspaceTab = (typeof WORKSPACE_TABS)[number];

export interface WorkspaceContext {
  project: Project;
  /** False for viewers and for archived projects: hide every add/edit control. */
  canEdit: boolean;
}

export function useWorkspace(): WorkspaceContext {
  return useOutletContext<WorkspaceContext>();
}

/**
 * The project workspace (spec 5.3): header, URL-based tabs and the current
 * tab below. Opening a project also wakes the AI service (spec 21).
 */
export function ProjectWorkspace() {
  const { t } = useTranslation(['projects', 'common']);
  const { projectId = '' } = useParams();
  const { pathname } = useLocation();
  const project = useProject(projectId);
  const warmup = useAiWarmup();

  if (project.isPending) {
    return (
      <div className="flex flex-col gap-4" aria-busy="true">
        <Skeleton className="h-8 w-72" />
        <Skeleton className="h-4 w-full max-w-xl" />
        <Skeleton className="mt-4 h-10 w-full" />
        <Skeleton className="h-64 w-full" />
      </div>
    );
  }

  if (project.isError) {
    const notFound = normalizeError(project.error).status === 404;
    return (
      <EmptyState
        icon={FolderX}
        title={notFound ? t('workspace.not_found_title') : t('common:errors.unknown')}
        description={notFound ? t('workspace.not_found_body') : undefined}
        action={
          <Link to="/projects" className="text-sm font-medium text-primary hover:underline">
            {t('workspace.back')}
          </Link>
        }
      />
    );
  }

  const data = project.data;
  const archived = data.status === 'archived';
  const context: WorkspaceContext = { project: data, canEdit: data.role !== 'viewer' && !archived };

  return (
    <div className="flex flex-col gap-6">
      <div className="flex flex-col gap-3">
        <Link
          to="/projects"
          className="inline-flex w-fit items-center gap-1.5 text-sm text-muted hover:text-fg"
        >
          <ArrowLeft aria-hidden="true" className="size-4" />
          {t('workspace.back')}
        </Link>
        <div className="flex items-start justify-between gap-4">
          <div className="flex min-w-0 flex-col gap-1.5">
            <div className="flex flex-wrap items-center gap-2">
              <h1 className="text-2xl break-words">{data.title}</h1>
              {archived && <Badge tone="warning">{t('list.status_archived')}</Badge>}
              {data.role !== 'owner' && <Badge>{t(`role.${data.role}`)}</Badge>}
            </div>
            {data.research_question && (
              <p className="max-w-3xl text-sm text-muted">{data.research_question}</p>
            )}
          </div>
          <ProjectActions project={data} showOpen={false} />
        </div>
      </div>

      {archived && data.role === 'owner' && <ArchivedNotice project={data} />}
      {data.role === 'viewer' && <Alert tone="info">{t('workspace.viewer_notice')}</Alert>}
      {warmup.data === false && (
        <p role="status" className="flex items-center gap-2 text-sm text-muted">
          <Loader2 aria-hidden="true" className="size-4 animate-spin motion-reduce:animate-none" />
          {t('workspace.warming')}
        </p>
      )}

      <nav
        aria-label={t('workspace.tabs_label')}
        className="-mx-4 overflow-x-auto px-4 [scrollbar-width:none] sm:mx-0 sm:px-0"
      >
        <ul className="inline-flex min-w-max gap-0.5 rounded-full border border-border bg-surface p-1">
          {WORKSPACE_TABS.map((tab) => (
            <li key={tab}>
              <NavLink
                to={tab}
                className={({ isActive }) =>
                  cn(
                    'flex h-8 items-center rounded-full px-3.5 text-sm font-medium whitespace-nowrap transition-colors pointer-coarse:h-11',
                    isActive
                      ? 'bg-bg text-fg shadow-[0_0_0_1px_var(--border),0_1px_2px_rgb(0_0_0/0.06)]'
                      : 'text-muted hover:bg-surface-2 hover:text-fg',
                  )
                }
              >
                {t(`workspace.tabs.${tab}`)}
              </NavLink>
            </li>
          ))}
        </ul>
      </nav>

      <EvidencePanelProvider projectId={data.id}>
        {/* Each tab fades in on its own; the header above stays still. */}
        <div key={pathname} className="animate-slide-in">
          <Outlet context={context} />
        </div>
      </EvidencePanelProvider>
    </div>
  );
}

function ArchivedNotice({ project }: { project: Project }) {
  const { t } = useTranslation('projects');
  return (
    <Alert tone="warning">
      <span className="flex flex-wrap items-center justify-between gap-3">
        {t('workspace.archived_notice')}
        <RestoreButton project={project} />
      </span>
    </Alert>
  );
}

function RestoreButton({ project }: { project: Project }) {
  const { t } = useTranslation('projects');
  const update = useUpdateProject(project.id);
  return (
    <Button
      size="sm"
      variant="secondary"
      loading={update.isPending}
      onClick={() =>
        update.mutate(
          { status: 'active' },
          {
            onSuccess: () => toast({ tone: 'success', title: t('toast.restored') }),
            onError: (error) => toastError(error, t),
          },
        )
      }
    >
      {t('actions.restore')}
    </Button>
  );
}
