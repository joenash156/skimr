import {
  ArrowRight,
  FileCheck2,
  FileSearch,
  FileText,
  FolderKanban,
  FolderPlus,
  Loader2,
  Quote,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { lazy, Suspense } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Alert } from '@/components/ui/Alert';
import { Card } from '@/components/ui/Card';
import { EmptyState } from '@/components/ui/EmptyState';
import { ProgressBar } from '@/components/ui/ProgressBar';
import { Skeleton } from '@/components/ui/Skeleton';
import { ProjectCard } from '@/features/projects/ProjectCard';
import { useProjects } from '@/features/projects/queries';
import { useOverview, useUsage, type UsageMeter } from '@/features/usage/queries';
import { useAuth } from '@/lib/auth/useAuth';
import { formatBytes, formatTime } from '@/lib/format';

function greetingKey(hour: number): string {
  if (hour < 12) return 'greeting_morning';
  if (hour < 18) return 'greeting_afternoon';
  return 'greeting_evening';
}

/** Overview (spec 5.3): recent projects, sources processing now, quota meters, quick actions. */
// recharts is large: the charts load after the numbers, without blocking the page.
const SourcesPerDayChart = lazy(async () => ({
  default: (await import('./OverviewCharts')).SourcesPerDayChart,
}));
const SourcesByTypeChart = lazy(async () => ({
  default: (await import('./OverviewCharts')).SourcesByTypeChart,
}));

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

      <StatsAndCharts />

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

/** The headline numbers (stat cards), then two charts (F20 / spec 5.3 Overview). */
function StatsAndCharts() {
  const { t, i18n } = useTranslation('overview');
  const overview = useOverview();
  const number = new Intl.NumberFormat(i18n.language);

  if (overview.isError) return <Alert tone="danger">{t('stats.load_failed')}</Alert>;

  const data = overview.data;
  const stats: { key: string; label: string; value: string; hint?: string; icon: LucideIcon }[] =
    data
      ? [
          {
            key: 'projects',
            label: t('stats.projects'),
            value: number.format(data.projects),
            icon: FolderKanban,
          },
          {
            key: 'sources',
            label: t('stats.sources'),
            value: number.format(data.sources),
            hint: t('stats.ready', { count: data.ready_sources }),
            icon: FileText,
          },
          {
            key: 'findings',
            label: t('stats.findings'),
            value: number.format(data.findings),
            hint: t('stats.findings_hint'),
            icon: Quote,
          },
          {
            key: 'syntheses',
            label: t('stats.syntheses'),
            value: number.format(data.syntheses),
            icon: FileCheck2,
          },
        ]
      : [];

  return (
    <section aria-label={t('stats.label')} className="flex flex-col gap-4">
      <ul className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        {data
          ? stats.map(({ key, label, value, hint, icon: Icon }) => (
              <li
                key={key}
                className="flex flex-col gap-2 rounded-card border border-border bg-bg p-4"
              >
                <span className="flex items-center justify-between gap-2 text-xs font-medium text-muted">
                  {label}
                  <Icon aria-hidden="true" className="size-4" />
                </span>
                <span className="text-2xl font-semibold tracking-[-0.02em] text-fg tabular-nums">
                  {value}
                </span>
                {hint && <span className="text-xs text-muted">{hint}</span>}
              </li>
            ))
          : Array.from({ length: 4 }, (_, index) => (
              <li key={index} aria-hidden="true">
                <Skeleton className="h-[6.5rem]" />
              </li>
            ))}
      </ul>
      <div className="grid gap-4 lg:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]">
        {data ? (
          <Suspense
            fallback={
              <>
                <Skeleton className="h-64" />
                <Skeleton className="h-64" />
              </>
            }
          >
            <SourcesPerDayChart data={data.sources_per_day} />
            <SourcesByTypeChart data={data.sources_by_type} />
          </Suspense>
        ) : (
          <>
            <Skeleton className="h-64" />
            <Skeleton className="h-64" />
          </>
        )}
      </div>
    </section>
  );
}
