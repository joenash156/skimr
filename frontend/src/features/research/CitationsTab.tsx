import { useQueryClient } from '@tanstack/react-query';
import type { Core, ElementDefinition } from 'cytoscape';
import { Loader2, Network, Table2, Waypoints } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { SourceTypeBadge } from '@/components/research/SourceTypeBadge';
import { Alert } from '@/components/ui/Alert';
import { EmptyState } from '@/components/ui/EmptyState';
import { Skeleton } from '@/components/ui/Skeleton';
import type { CitationGraph, CitationNode } from '@/features/discover/api';
import { discoverKeys, useCitationGraph } from '@/features/discover/queries';
import { useWorkspace } from '@/features/projects/workspace/ProjectWorkspace';
import type { Job } from '@/features/sources/api';
import { errorMessage } from '@/lib/api/errors';
import { cn } from '@/lib/cn';
import { isRunning, useWatchedJob } from './queries';

/** Theme colours that read on both backgrounds; sources without a theme are grey. */
const THEME_COLOURS = ['#0d9488', '#d97706', '#7c3aed', '#2563eb', '#db2777', '#65a30d'];
const NO_THEME = '#94a3b8';

const SHAPES: Record<CitationNode['source_type'], string> = {
  pdf: 'ellipse',
  images: 'hexagon',
  url: 'round-rectangle',
  text: 'diamond',
  discovered: 'triangle',
};

/** 0 citations -> 22 px, ~1,000 -> 60 px (log scale, so one classic doesn't dwarf the rest). */
export function nodeSize(citedBy: number): number {
  return Math.round(22 + Math.min(38, Math.log10(citedBy + 1) * 12.7));
}

export function themeColours(
  nodes: readonly CitationNode[],
): Map<string, { name: string; colour: string }> {
  const themes = new Map<string, { name: string; colour: string }>();
  for (const node of nodes) {
    if (node.theme_id && !themes.has(node.theme_id)) {
      themes.set(node.theme_id, {
        name: node.theme_name ?? '',
        colour: THEME_COLOURS[themes.size % THEME_COLOURS.length] ?? NO_THEME,
      });
    }
  }
  return themes;
}

/** True when <html> has the dark class (spec 14.4); updates when the theme switches. */
function useDarkMode(): boolean {
  const [dark, setDark] = useState(() => document.documentElement.classList.contains('dark'));
  useEffect(() => {
    const observer = new MutationObserver(() =>
      setDark(document.documentElement.classList.contains('dark')),
    );
    observer.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
    return () => observer.disconnect();
  }, []);
  return dark;
}

/** The Citation map tab (spec 5.3, F13): who cites whom inside the project. */
export function CitationsTab() {
  const { t } = useTranslation(['research', 'common']);
  const { project } = useWorkspace();
  const client = useQueryClient();
  const graph = useCitationGraph(project.id);
  const [view, setView] = useState<'map' | 'table'>('map');
  const [selected, setSelected] = useState<string | null>(null);

  const onDone = useCallback(
    (_job: Job) => void client.invalidateQueries({ queryKey: discoverKeys.graph(project.id) }),
    [client, project.id],
  );
  const job = useWatchedJob(graph.data?.job, onDone);

  if (graph.isPending) return <Skeleton className="h-[28rem] w-full" />;
  if (graph.isError) {
    return (
      <Alert tone="danger" title={t('citations.load_failed')}>
        {errorMessage(graph.error, t)}
      </Alert>
    );
  }

  const data = graph.data;
  const node = data.nodes.find((item) => item.id === selected) ?? null;

  return (
    <section aria-labelledby="citations-heading" className="flex flex-col gap-4">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="flex flex-col gap-1">
          <h2 id="citations-heading" className="text-lg font-semibold">
            {t('citations.title')}
          </h2>
          <p className="text-xs text-muted">{t('citations.hint')}</p>
        </div>
        {data.nodes.length > 0 && (
          <div
            role="group"
            aria-label={t('citations.view_label')}
            className="inline-flex h-10 items-center gap-0.5 rounded-full border border-border bg-surface p-1 pointer-coarse:h-11"
          >
            {(['map', 'table'] as const).map((value) => {
              const Icon = value === 'map' ? Network : Table2;
              return (
                <button
                  key={value}
                  type="button"
                  aria-pressed={view === value}
                  onClick={() => setView(value)}
                  className={cn(
                    'flex h-full items-center gap-1.5 rounded-full px-3.5 text-sm font-medium',
                    view === value
                      ? 'bg-bg text-fg shadow-[0_0_0_1px_var(--border)]'
                      : 'text-muted hover:text-fg',
                  )}
                >
                  <Icon aria-hidden="true" className="size-4" />
                  {t(`citations.view_${value}`)}
                </button>
              );
            })}
          </div>
        )}
      </div>

      {isRunning(job) && (
        <p role="status" className="inline-flex items-center gap-2 text-sm text-muted">
          <Loader2 aria-hidden="true" className="size-4 animate-spin motion-reduce:animate-none" />
          {t('citations.running')}
        </p>
      )}

      {data.nodes.length < 2 ? (
        <EmptyState
          icon={Waypoints}
          title={t('citations.empty_title')}
          description={t('citations.empty_body')}
        />
      ) : (
        <>
          {data.edges.length === 0 && <Alert tone="info">{t('citations.no_edges')}</Alert>}
          <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_18rem]">
            {view === 'map' ? (
              <GraphCanvas graph={data} selected={selected} onSelect={setSelected} />
            ) : (
              <GraphTable graph={data} />
            )}
            <aside className="flex flex-col gap-4">
              {node && <NodeDetails node={node} />}
              <RankedList
                title={t('citations.most_cited')}
                nodes={[...data.nodes]
                  .filter((item) => item.in_degree > 0)
                  .sort((a, b) => b.in_degree - a.in_degree)
                  .slice(0, 5)}
                value={(item) => t('citations.cited_in_set', { count: item.in_degree })}
                onSelect={setSelected}
              />
              <RankedList
                title={t('citations.bridging')}
                nodes={[...data.nodes]
                  .filter((item) => item.betweenness > 0)
                  .sort((a, b) => b.betweenness - a.betweenness)
                  .slice(0, 5)}
                value={(item) =>
                  t('citations.bridging_score', { percent: Math.round(item.betweenness * 100) })
                }
                onSelect={setSelected}
              />
            </aside>
          </div>
        </>
      )}
    </section>
  );
}

function GraphCanvas({
  graph,
  selected,
  onSelect,
}: {
  graph: CitationGraph;
  selected: string | null;
  onSelect: (id: string | null) => void;
}) {
  const { t } = useTranslation('research');
  const container = useRef<HTMLDivElement>(null);
  const cy = useRef<Core | null>(null);
  const dark = useDarkMode();
  const [failed, setFailed] = useState(false);
  const themes = useMemo(() => themeColours(graph.nodes), [graph.nodes]);

  useEffect(() => {
    let cancelled = false;
    const element = container.current;
    if (!element) return;
    const ink = dark ? '#e5e7eb' : '#111827';
    const line = dark ? '#4b5563' : '#cbd5e1';
    const elements: ElementDefinition[] = [
      ...graph.nodes.map((item) => ({
        data: {
          id: item.id,
          label:
            (item.title ?? '').length > 28
              ? `${(item.title ?? '').slice(0, 27)}…`
              : (item.title ?? ''),
          size: nodeSize(item.cited_by_count),
          colour: item.theme_id ? (themes.get(item.theme_id)?.colour ?? NO_THEME) : NO_THEME,
          shape: SHAPES[item.source_type],
        },
      })),
      ...graph.edges.map((edge) => ({
        data: { id: `${edge.source}->${edge.target}`, source: edge.source, target: edge.target },
      })),
    ];

    // Loaded on demand: the citation map is the only screen that needs it.
    import('cytoscape')
      .then(({ default: cytoscape }) => {
        if (cancelled) return;
        cy.current?.destroy();
        const instance = cytoscape({
          container: element,
          elements,
          wheelSensitivity: 0.2,
          style: [
            {
              selector: 'node',
              style: {
                width: 'data(size)',
                height: 'data(size)',
                shape: 'data(shape)' as never,
                'background-color': 'data(colour)',
                label: 'data(label)',
                color: ink,
                'font-size': 9,
                'text-valign': 'bottom',
                'text-margin-y': 4,
                'text-wrap': 'ellipsis',
                'text-max-width': '120px',
              },
            },
            { selector: 'node:selected', style: { 'border-width': 3, 'border-color': ink } },
            {
              selector: 'edge',
              style: {
                width: 1.5,
                'line-color': line,
                'target-arrow-color': line,
                'target-arrow-shape': 'triangle',
                'curve-style': 'bezier',
              },
            },
          ],
          layout: {
            name: 'cose',
            animate: false,
            nodeRepulsion: () => 22000,
            idealEdgeLength: () => 130,
            nodeOverlap: 24,
            padding: 32,
          },
        });
        instance.on('tap', 'node', (event) => onSelect(event.target.id() as string));
        instance.on('tap', (event) => {
          if (event.target === instance) onSelect(null);
        });
        cy.current = instance;
      })
      .catch(() => setFailed(true));

    return () => {
      cancelled = true;
      cy.current?.destroy();
      cy.current = null;
    };
  }, [graph, dark, themes, onSelect]);

  useEffect(() => {
    const instance = cy.current;
    if (!instance) return;
    instance.nodes().unselect();
    if (selected) instance.getElementById(selected).select();
  }, [selected]);

  return (
    <div className="flex flex-col gap-3">
      <div
        ref={container}
        role="img"
        aria-label={t('citations.map_label', {
          nodes: graph.nodes.length,
          edges: graph.edges.length,
        })}
        className="h-[28rem] w-full rounded-card border border-border bg-surface"
      />
      {failed && <Alert tone="warning">{t('citations.map_failed')}</Alert>}
      {themes.size > 0 && (
        <ul
          aria-label={t('citations.legend')}
          className="flex flex-wrap gap-x-4 gap-y-1.5 text-xs text-muted"
        >
          {[...themes.values()].map((theme) => (
            <li key={theme.colour + theme.name} className="inline-flex items-center gap-1.5">
              <span
                className="size-2.5 rounded-full"
                style={{ backgroundColor: theme.colour }}
                aria-hidden="true"
              />
              {theme.name}
            </li>
          ))}
          <li className="inline-flex items-center gap-1.5">
            <span
              className="size-2.5 rounded-full"
              style={{ backgroundColor: NO_THEME }}
              aria-hidden="true"
            />
            {t('citations.no_theme')}
          </li>
        </ul>
      )}
    </div>
  );
}

/** The accessible alternative to the map (brief B4 task 4). */
function GraphTable({ graph }: { graph: CitationGraph }) {
  const { t, i18n } = useTranslation(['research', 'sources']);
  const number = new Intl.NumberFormat(i18n.language);
  const rows = [...graph.nodes].sort(
    (a, b) => b.in_degree - a.in_degree || b.cited_by_count - a.cited_by_count,
  );
  return (
    <div className="overflow-x-auto rounded-card border border-border">
      <table className="w-full min-w-[640px] text-sm">
        <caption className="sr-only">{t('citations.title')}</caption>
        <thead className="bg-surface text-xs text-muted">
          <tr>
            <th scope="col" className="px-4 py-2.5 text-start font-medium">
              {t('citations.columns.source')}
            </th>
            <th scope="col" className="px-4 py-2.5 text-start font-medium">
              {t('citations.columns.theme')}
            </th>
            <th scope="col" className="px-4 py-2.5 text-end font-medium">
              {t('citations.columns.in_set')}
            </th>
            <th scope="col" className="px-4 py-2.5 text-end font-medium">
              {t('citations.columns.worldwide')}
            </th>
            <th scope="col" className="px-4 py-2.5 text-end font-medium">
              {t('citations.columns.bridging')}
            </th>
          </tr>
        </thead>
        <tbody className="divide-y divide-border">
          {rows.map((row) => (
            <tr key={row.id}>
              <th scope="row" className="px-4 py-2.5 text-start font-normal">
                <span className="block font-medium text-fg">
                  {row.title ?? t('sources:table.untitled')}
                </span>
                <span className="text-xs text-muted">{row.year ?? '—'}</span>
              </th>
              <td className="px-4 py-2.5 text-muted">{row.theme_name ?? '—'}</td>
              <td className="px-4 py-2.5 text-end tabular-nums">{row.in_degree}</td>
              <td className="px-4 py-2.5 text-end tabular-nums">
                {number.format(row.cited_by_count)}
              </td>
              <td className="px-4 py-2.5 text-end tabular-nums">
                {Math.round(row.betweenness * 100)}%
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function RankedList({
  title,
  nodes,
  value,
  onSelect,
}: {
  title: string;
  nodes: CitationNode[];
  value: (node: CitationNode) => string;
  onSelect: (id: string) => void;
}) {
  const { t } = useTranslation(['research', 'sources']);
  return (
    <section className="flex flex-col gap-2 rounded-card border border-border p-4">
      <h3 className="text-sm font-semibold">{title}</h3>
      {nodes.length === 0 ? (
        <p className="text-xs text-muted">{t('citations.none_yet')}</p>
      ) : (
        <ol className="flex flex-col gap-1">
          {nodes.map((node) => (
            <li key={node.id}>
              <button
                type="button"
                onClick={() => onSelect(node.id)}
                className="flex w-full flex-col rounded-control px-2 py-1.5 text-start hover:bg-surface-2"
              >
                <span className="line-clamp-2 text-sm text-fg">
                  {node.title ?? t('sources:table.untitled')}
                </span>
                <span className="text-xs text-muted">{value(node)}</span>
              </button>
            </li>
          ))}
        </ol>
      )}
    </section>
  );
}

function NodeDetails({ node }: { node: CitationNode }) {
  const { t, i18n } = useTranslation(['research', 'sources']);
  return (
    <section
      aria-live="polite"
      className="flex flex-col gap-2 rounded-card border border-primary/40 bg-primary-subtle p-4"
    >
      <h3 className="text-sm font-semibold">{node.title ?? t('sources:table.untitled')}</h3>
      <div className="flex flex-wrap items-center gap-2 text-xs text-muted">
        <SourceTypeBadge source={node} />
        {node.year && <span>{node.year}</span>}
      </div>
      <dl className="grid grid-cols-2 gap-x-3 gap-y-1 text-xs">
        <dt className="text-muted">{t('citations.columns.in_set')}</dt>
        <dd className="text-end tabular-nums">{node.in_degree}</dd>
        <dt className="text-muted">{t('citations.columns.worldwide')}</dt>
        <dd className="text-end tabular-nums">
          {new Intl.NumberFormat(i18n.language).format(node.cited_by_count)}
        </dd>
        <dt className="text-muted">{t('citations.columns.theme')}</dt>
        <dd className="text-end">{node.theme_name ?? '—'}</dd>
      </dl>
    </section>
  );
}
