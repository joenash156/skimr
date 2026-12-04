import { FileText, Loader2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/Badge';
import { formatRelative } from '@/lib/format';
import type { Project } from './api';
import { ProjectActions } from './ProjectActions';

/**
 * A project in the card view. The whole card is the link (a stretched link on
 * the title), and the actions menu sits above it.
 */
export function ProjectCard({ project }: { project: Project }) {
  const { t, i18n } = useTranslation('projects');
  return (
    <article className="group relative flex w-full flex-col gap-3 rounded-card border border-border bg-bg p-5 transition-colors hover:border-muted focus-within:border-muted">
      <div className="flex items-start justify-between gap-3">
        <h2 className="text-base leading-snug font-semibold">
          <Link
            to={`/projects/${project.id}`}
            className="text-fg after:absolute after:inset-0 after:rounded-card after:content-[''] focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-offset-2 focus-visible:after:outline-primary"
          >
            {project.title}
          </Link>
        </h2>
        <div className="relative z-10 -me-2 -mt-1.5">
          <ProjectActions project={project} />
        </div>
      </div>

      <p className="line-clamp-2 text-sm text-muted">
        {project.research_question ?? <span className="italic">{t('card.no_question')}</span>}
      </p>

      <div className="mt-auto flex flex-wrap items-center gap-2 pt-2 text-xs text-muted">
        <span className="inline-flex items-center gap-1">
          <FileText aria-hidden="true" className="size-3.5" />
          {t('card.sources', { count: project.source_count })}
        </span>
        {project.processing_count > 0 && (
          <Badge tone="primary">
            <Loader2
              aria-hidden="true"
              className="size-3 animate-spin motion-reduce:animate-none"
            />
            {t('card.processing', { count: project.processing_count })}
          </Badge>
        )}
        {project.role !== 'owner' && <Badge>{t(`role.${project.role}`)}</Badge>}
        <span className="ms-auto">
          {t('card.updated', { date: formatRelative(project.updated_at, i18n.language) })}
        </span>
      </div>
    </article>
  );
}
