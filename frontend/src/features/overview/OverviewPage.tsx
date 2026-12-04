import { ArrowRight, FileSearch, FolderKanban, FolderPlus, Loader2 } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Alert } from '@/components/ui/Alert';
import { Card } from '@/components/ui/Card';
import { EmptyState } from '@/components/ui/EmptyState';
import { ProgressBar } from '@/components/ui/ProgressBar';
import { Skeleton } from '@/components/ui/Skeleton';
import { ProjectCard } from '@/features/projects/ProjectCard';
import { useProjects } from '@/features/projects/queries';
import { useUsage, type UsageMeter } from '@/features/usage/queries';
import { useAuth } from '@/lib/auth/useAuth';
import { formatBytes, formatTime } from '@/lib/format';

function greetingKey(hour: number): string {
  if (hour < 12) return 'greeting_morning';
  if (hour < 18) return 'greeting_afternoon';
  return 'greeting_evening';
}

/** Overview (spec 5.3): recent projects, sources processing now, quota meters, quick actions. */
export function OverviewPage() {
  const { t } = useTranslation('overview');
  const { user } = useAuth();
  // Recent work, and every project with sources still processing, from one request.
  const recent = useProjects({ page: 1, per_page: 24, status: 'active', sort: 'updated' });
  const projects = recent.data?.items ?? [];
  const processing = projects.filter((project) => project.processing_count > 0);

  return (
    <div className="flex flex-col gap-8">
      <div className="flex flex-col gap-1">
        <h1 className="text-2xl">
          {t(greetingKey(new Date().getHours()), { name: user?.first_name ?? '' })}
        </h1>
        <p className="text-sm text-muted">{t('subtitle')}</p>
      </div>

      <section aria-label={t('quick.label')}>
        <ul className="grid gap-3 sm:grid-cols-3">
          <QuickAction
            to="/projects?new=1"
            icon={FolderPlus}
            title={t('quick.new_project')}
            hint={t('quick.new_project_hint')}
          />
          <QuickAction
            to="/find-sources"
            icon={FileSearch}
            title={t('quick.find')}
            hint={t('quick.find_hint')}
          />
          <QuickAction
            to="/projects"
            icon={FolderKanban}
            title={t('quick.projects')}
            hint={t('quick.projects_hint')}
          />
        </ul>
      </section>

      <div className="grid gap-8 lg:grid-cols-[minmax(0,1fr)_22rem]">
        <section aria-labelledby="recent-heading" className="flex flex-col gap-4">
          <div className="flex items-center justify-between gap-3">
            <h2 id="recent-heading" className="text-lg font-semibold">
              {t('recent.title')}
            </h2>
            {projects.length > 0 && (
              <Link
                to="/projects"
                className="inline-flex items-center gap-1 text-sm font-medium text-primary hover:underline"
              >
                {t('recent.all')}
                <ArrowRight aria-hidden="true" className="size-4 rtl:rotate-180" />
              </Link>
            )}
          </div>
          {recent.isPending ? (
            <div className="grid gap-4 sm:grid-cols-2" aria-hidden="true">
              <Skeleton className="h-44" />
              <Skeleton className="h-44" />
            </div>
          ) : projects.length === 0 ? (
            <EmptyState
              icon={FolderPlus}
              title={t('recent.empty_title')}
              description={t('recent.empty_body')}
              action={
                <Link
                  to="/projects?new=1"
                  className="text-sm font-medium text-primary hover:underline"
                >
                  {t('quick.new_project')}
                </Link>
              }
            />
          ) : (
            <ul className="grid gap-4 sm:grid-cols-2">
              {projects.slice(0, 4).map((project) => (
                <li key={project.id} className="flex">
                  <ProjectCard project={project} />
                </li>
              ))}
            </ul>
          )}
        </section>

        <aside className="flex flex-col gap-6">
          <Card className="flex flex-col gap-3">
            <h2 className="text-base font-semibold">{t('processing.title')}</h2>
            {processing.length === 0 ? (
              <p className="text-sm text-muted">{t('processing.empty')}</p>
            ) : (
              <ul className="flex flex-col gap-2">
                {processing.map((project) => (
                  <li key={project.id}>
                    <Link
                      to={`/projects/${project.id}/sources`}
                      className="flex items-center gap-3 rounded-control px-2 py-2 hover:bg-surface-2"
                    >
                      <Loader2
                        aria-hidden="true"
                        className="size-4 shrink-0 animate-spin text-primary motion-reduce:animate-none"
                      />
                      <span className="flex min-w-0 flex-col">
                        <span className="truncate text-sm font-medium">{project.title}</span>
                        <span className="text-xs text-muted">
                          {t('processing.count', { count: project.processing_count })}
                        </span>
                      </span>
                    </Link>
                  </li>
                ))}
              </ul>
            )}
          </Card>
          <UsageCard />
        </aside>
      </div>
    </div>
  );
}

function QuickAction({
  to,
  icon: Icon,
  title,
  hint,
}: {
  to: string;
  icon: LucideIcon;
  title: string;
  hint: string;
}) {
  return (
    <li>
      <Link
        to={to}
        className="flex h-full items-start gap-3 rounded-card border border-border bg-bg p-4 transition-colors hover:border-muted"
      >
        <span className="flex size-9 shrink-0 items-center justify-center rounded-control border border-border bg-surface text-primary">
          <Icon aria-hidden="true" className="size-4" />
        </span>
        <span className="flex flex-col gap-0.5">
          <span className="text-sm font-semibold text-fg">{title}</span>
          <span className="text-xs text-muted">{hint}</span>
        </span>
      </Link>
    </li>
  );
}

/** The F20 quota meters. */
function UsageCard() {
  const { t, i18n } = useTranslation('overview');
  const usage = useUsage();

  return (
    <Card className="flex flex-col gap-4">
      <h2 className="text-base font-semibold">{t('usage.title')}</h2>
      {usage.isPending ? (
        <div className="flex flex-col gap-3" aria-hidden="true">
          <Skeleton className="h-8" />
          <Skeleton className="h-8" />
          <Skeleton className="h-8" />
        </div>
      ) : usage.isError ? (
        <Alert tone="danger">{t('usage.load_failed')}</Alert>
      ) : (
        <>
          <Meter label={t('usage.ai_requests')} meter={usage.data.ai_requests} />
          <Meter label={t('usage.sources')} meter={usage.data.sources} />
          <Meter
            label={t('usage.storage')}
            meter={usage.data.storage_bytes}
            display={t('usage.storage_value', {
              used: formatBytes(usage.data.storage_bytes.used, i18n.language),
              limit: formatBytes(usage.data.storage_bytes.limit, i18n.language),
            })}
          />
          <Meter label={t('usage.links_added')} meter={usage.data.links_added} />
          <p className="text-xs text-muted">
            {t('usage.resets', { time: formatTime(usage.data.resets_at, i18n.language) })}
          </p>
        </>
      )}
    </Card>
  );
}

function Meter({ label, meter, display }: { label: string; meter: UsageMeter; display?: string }) {
  const percent = meter.limit > 0 ? Math.min(100, Math.round((meter.used / meter.limit) * 100)) : 0;
  return (
    <div className="flex flex-col gap-1.5">
      <div className="flex items-baseline justify-between gap-3 text-sm">
        <span className="text-fg">{label}</span>
        <span className="text-xs text-muted tabular-nums">
          {display ?? `${meter.used} / ${meter.limit}`}
        </span>
      </div>
      <ProgressBar
        value={percent}
        label={label}
        tone={percent >= 90 ? 'danger' : percent >= 75 ? 'warning' : 'neutral'}
      />
    </div>
  );
}
