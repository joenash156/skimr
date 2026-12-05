import { FolderPlus, LayoutGrid, List, Plus, SearchX } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { Alert } from '@/components/ui/Alert';
import { Badge } from '@/components/ui/Badge';
import { Button } from '@/components/ui/Button';
import { EmptyState } from '@/components/ui/EmptyState';
import { Input } from '@/components/ui/Input';
import { Select } from '@/components/ui/Select';
import { Skeleton } from '@/components/ui/Skeleton';
import { cn } from '@/lib/cn';
import { errorMessage } from '@/lib/api/errors';
import { formatRelative } from '@/lib/format';
import type { ListProjectsParams, Project } from './api';
import { ProjectActions } from './ProjectActions';
import { ProjectCard } from './ProjectCard';
import { ProjectFormDialog } from './ProjectFormDialog';
import { useProjects } from './queries';

type View = 'cards' | 'table';
type Sort = NonNullable<ListProjectsParams['sort']>;
type Status = NonNullable<ListProjectsParams['status']>;

const PER_PAGE = 12;
const VIEW_KEY = 'skimr.projects.view';

function readView(): View {
  try {
    return localStorage.getItem(VIEW_KEY) === 'table' ? 'table' : 'cards';
  } catch {
    return 'cards';
  }
}

/** Projects list (spec 5.3): cards or table, search, sort, archived filter, "New project". */
export function ProjectsPage() {
  const { t, i18n } = useTranslation(['projects', 'common']);
  const navigate = useNavigate();
  const [params, setParams] = useSearchParams();
  const [view, setView] = useState<View>(readView);
  const [creating, setCreating] = useState(params.get('new') === '1');

  const status: Status = params.get('status') === 'archived' ? 'archived' : 'active';
  const sort: Sort =
    (['created', 'title'] as const).find((value) => value === params.get('sort')) ?? 'updated';
  const page = Math.max(1, Number(params.get('page')) || 1);
  const query = params.get('q') ?? '';
  const [search, setSearch] = useState(query);

  const update = (changes: Record<string, string | null>) =>
    setParams(
      (current) => {
        const next = new URLSearchParams(current);
        for (const [key, value] of Object.entries(changes)) {
          if (value === null || value === '') next.delete(key);
          else next.set(key, value);
        }
        if (!('page' in changes)) next.delete('page');
        next.delete('new');
        return next;
      },
      { replace: true },
    );

  // Search as you type, after a short pause.
  useEffect(() => {
    if (search.trim() === query) return;
    const timer = setTimeout(() => update({ q: search.trim() }), 300);
    return () => clearTimeout(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps -- update is recreated each render
  }, [search, query]);

  const chooseView = (next: View) => {
    setView(next);
    try {
      localStorage.setItem(VIEW_KEY, next);
    } catch {
      // Private browsing: the choice just isn't remembered.
    }
  };

  const projects = useProjects({
    page,
    per_page: PER_PAGE,
    status,
    sort,
    ...(query ? { q: query } : {}),
  });
  const items = projects.data?.items ?? [];
  const total = projects.data?.meta.total ?? 0;
  const pages = Math.max(1, Math.ceil(total / PER_PAGE));

  return (
    <div className="flex flex-col gap-6">
      <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div className="flex flex-col gap-1">
          <h1 className="text-2xl">{t('list.title')}</h1>
          <p className="text-sm text-muted">{t('list.description')}</p>
        </div>
        <Button onClick={() => setCreating(true)} className="self-start sm:self-auto">
          <Plus aria-hidden="true" className="size-4" />
          {t('list.new')}
        </Button>
      </div>

      <div className="flex flex-col gap-3 lg:flex-row lg:items-end">
        <Input
          label={t('list.search')}
          hideLabel
          type="search"
          placeholder={t('list.search_placeholder')}
          value={search}
          onChange={(event) => setSearch(event.target.value)}
          className="lg:max-w-sm lg:flex-1"
        />
        <div className="flex flex-wrap items-center gap-2 lg:ms-auto">
          <Segmented
            label={t('list.status_label')}
            value={status}
            options={[
              { value: 'active', label: t('list.status_active') },
              { value: 'archived', label: t('list.status_archived') },
            ]}
            onChange={(value) => update({ status: value === 'active' ? null : value })}
          />
          <Select
            label={t('list.sort')}
            hideLabel
            value={sort}
            onChange={(event) =>
              update({ sort: event.target.value === 'updated' ? null : event.target.value })
            }
            options={[
              { value: 'updated', label: t('list.sort_updated') },
              { value: 'created', label: t('list.sort_created') },
              { value: 'title', label: t('list.sort_title') },
            ]}
            className="w-44"
          />
          <Segmented
            label={t('list.view_label')}
            value={view}
            iconOnly
            options={[
              { value: 'cards', label: t('list.view_cards'), icon: LayoutGrid },
              { value: 'table', label: t('list.view_table'), icon: List },
            ]}
            onChange={(value) => chooseView(value as View)}
          />
        </div>
      </div>

      {projects.isPending ? (
        <ListSkeleton view={view} />
      ) : projects.isError ? (
        <Alert tone="danger" title={t('list.load_failed')}>
          {errorMessage(projects.error, t)}{' '}
          <button
            type="button"
            className="font-medium underline"
            onClick={() => void projects.refetch()}
          >
            {t('common:actions.retry')}
          </button>
        </Alert>
      ) : items.length === 0 ? (
        query ? (
          <EmptyState
            icon={SearchX}
            title={t('list.no_results_title', { query })}
            description={t('list.no_results_body')}
            action={
              <Button
                variant="secondary"
                onClick={() => {
                  setSearch('');
                  update({ q: null });
                }}
              >
                {t('list.clear_search')}
              </Button>
            }
          />
        ) : status === 'archived' ? (
          <EmptyState
            icon={FolderPlus}
            title={t('list.empty_archived_title')}
            description={t('list.empty_archived_body')}
          />
        ) : (
          <EmptyState
            icon={FolderPlus}
            title={t('list.empty_title')}
            description={t('list.empty_body')}
            action={
              <Button onClick={() => setCreating(true)}>
                <Plus aria-hidden="true" className="size-4" />
                {t('list.new')}
              </Button>
            }
          />
        )
      ) : view === 'cards' ? (
        <ul
          className={cn(
            'grid gap-4 sm:grid-cols-2 xl:grid-cols-3',
            projects.isPlaceholderData && 'opacity-60',
          )}
        >
          {items.map((project) => (
            <li key={project.id} className="flex">
              <ProjectCard project={project} />
            </li>
          ))}
        </ul>
      ) : (
        <ProjectTable items={items} language={i18n.language} dimmed={projects.isPlaceholderData} />
      )}

      {pages > 1 && (
        <nav
          className="flex items-center justify-between gap-3 text-sm"
          aria-label={t('list.page_status', { page, pages })}
        >
          <Button
            variant="secondary"
            size="sm"
            disabled={page <= 1}
            onClick={() => update({ page: String(page - 1) })}
          >
            {t('list.previous')}
          </Button>
          <span className="text-muted">{t('list.page_status', { page, pages })}</span>
          <Button
            variant="secondary"
            size="sm"
            disabled={page >= pages}
            onClick={() => update({ page: String(page + 1) })}
          >
            {t('list.next')}
          </Button>
        </nav>
      )}

      <ProjectFormDialog
        open={creating}
        onOpenChange={setCreating}
        onCreated={(project) => void navigate(`/projects/${project.id}`)}
      />
    </div>
  );
}

function ProjectTable({
  items,
  language,
  dimmed,
}: {
  items: Project[];
  language: string;
  dimmed: boolean;
}) {
  const { t } = useTranslation('projects');
  return (
    <div
      className={cn('overflow-x-auto rounded-card border border-border', dimmed && 'opacity-60')}
    >
      <table className="w-full min-w-[640px] text-sm">
        <thead className="bg-surface text-start text-xs text-muted">
          <tr>
            <th scope="col" className="px-4 py-2.5 text-start font-medium">
              {t('list.columns.title')}
            </th>
            <th scope="col" className="px-4 py-2.5 text-start font-medium">
              {t('list.columns.sources')}
            </th>
            <th scope="col" className="px-4 py-2.5 text-start font-medium">
              {t('list.columns.role')}
            </th>
            <th scope="col" className="px-4 py-2.5 text-start font-medium">
              {t('list.columns.updated')}
            </th>
            <th scope="col" className="w-12 px-2 py-2.5">
              <span className="sr-only">{t('actions.menu', { title: '' })}</span>
            </th>
          </tr>
        </thead>
        <tbody className="divide-y divide-border">
          {items.map((project) => (
            <tr key={project.id} className="hover:bg-surface">
              <td className="max-w-md px-4 py-3">
                <Link
                  to={`/projects/${project.id}`}
                  className="font-medium text-fg hover:underline"
                >
                  {project.title}
                </Link>
                {project.research_question && (
                  <p className="mt-0.5 truncate text-xs text-muted">{project.research_question}</p>
                )}
              </td>
              <td className="px-4 py-3 whitespace-nowrap text-muted">
                {t('card.sources', { count: project.source_count })}
                {project.processing_count > 0 && (
                  <Badge tone="primary" className="ms-2">
                    {t('card.processing', { count: project.processing_count })}
                  </Badge>
                )}
              </td>
              <td className="px-4 py-3 text-muted">{t(`role.${project.role}`)}</td>
              <td className="px-4 py-3 whitespace-nowrap text-muted">
                {formatRelative(project.updated_at, language)}
              </td>
              <td className="px-2 py-3 text-end">
                <ProjectActions project={project} />
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function ListSkeleton({ view }: { view: View }) {
  if (view === 'table') {
    return <Skeleton className="h-64 w-full" />;
  }
  return (
    <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3" aria-hidden="true">
      {Array.from({ length: 6 }, (_, index) => (
        <Skeleton key={index} className="h-44" />
      ))}
    </div>
  );
}

interface SegmentedOption {
  value: string;
  label: string;
  icon?: typeof List;
}

/** A small single-choice button group (toggle buttons with aria-pressed). */
function Segmented({
  label,
  value,
  options,
  onChange,
  iconOnly = false,
}: {
  label: string;
  value: string;
  options: SegmentedOption[];
  onChange: (value: string) => void;
  iconOnly?: boolean;
}) {
  return (
    <div
      role="group"
      aria-label={label}
      className="inline-flex h-10 items-center gap-0.5 rounded-full border border-border bg-surface p-1 pointer-coarse:h-11"
    >
      {options.map((option) => {
        const Icon = option.icon;
        const selected = option.value === value;
        return (
          <button
            key={option.value}
            type="button"
            aria-pressed={selected}
            aria-label={iconOnly ? option.label : undefined}
            title={iconOnly ? option.label : undefined}
            onClick={() => onChange(option.value)}
            className={cn(
              'flex h-full items-center gap-1.5 rounded-full px-3.5 text-sm font-medium transition-colors',
              selected
                ? 'bg-bg text-fg shadow-[0_0_0_1px_var(--border)]'
                : 'text-muted hover:text-fg',
              iconOnly && 'px-2.5',
            )}
          >
            {Icon && <Icon aria-hidden="true" className="size-4" />}
            {!iconOnly && option.label}
          </button>
        );
      })}
    </div>
  );
}
