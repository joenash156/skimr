import { Download, Loader2, Table2 } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useQueryClient } from '@tanstack/react-query';
import { SourceTypeBadge } from '@/components/research/SourceTypeBadge';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { EmptyState } from '@/components/ui/EmptyState';
import { Input } from '@/components/ui/Input';
import { Select } from '@/components/ui/Select';
import { Skeleton } from '@/components/ui/Skeleton';
import { Tooltip } from '@/components/ui/Tooltip';
import { useWorkspace } from '@/features/projects/workspace/ProjectWorkspace';
import { errorMessage } from '@/lib/api/errors';
import type { MethodCell, MethodRow, SourceRef } from './api';
import { useEvidencePanel } from './evidence/EvidencePanel';
import { isRunning, researchKeys, useMethods, useWatchedJob } from './queries';

export const METHOD_COLUMNS = [
  'design',
  'sample_size',
  'countries',
  'period',
  'data_collection',
  'analysis',
  'key_finding',
] as const;
type Column = (typeof METHOD_COLUMNS)[number];

/** CSV with every cell quoted, so commas and quotes in the text survive. */
export function methodsCsv(
  rows: readonly MethodRow[],
  headers: Record<'source' | Column, string>,
): string {
  const quote = (value: string) => `"${value.replace(/"/g, '""')}"`;
  const lines = [
    [headers.source, ...METHOD_COLUMNS.map((column) => headers[column])].map(quote).join(','),
  ];
  for (const row of rows) {
    lines.push(
      [row.source.title ?? '', ...METHOD_COLUMNS.map((column) => row[column]?.value ?? '')]
        .map(quote)
        .join(','),
    );
  }
  return `${lines.join('\r\n')}\r\n`;
}

/** The Methods tab (spec 5.3, F10): how each study was done, every cell backed by a quote. */
export function MethodsTab() {
  const { t } = useTranslation(['research', 'sources', 'common']);
  const { project } = useWorkspace();
  const client = useQueryClient();
  const methods = useMethods(project.id);
  const [design, setDesign] = useState('');
  const [country, setCountry] = useState('');

  const onDone = useCallback(() => {
    void client.invalidateQueries({ queryKey: researchKeys.methods(project.id) });
  }, [client, project.id]);
  const job = useWatchedJob(methods.data?.job, onDone);

  const rows = useMemo(() => methods.data?.rows ?? [], [methods.data]);
  const designs = useMemo(
    () =>
      [
        ...new Set(
          rows.map((row) => row.design?.value).filter((value): value is string => Boolean(value)),
        ),
      ].sort(),
    [rows],
  );
  const visible = rows.filter((row) => {
    if (design && row.design?.value !== design) return false;
    if (
      country &&
      !(row.countries?.value ?? '').toLowerCase().includes(country.trim().toLowerCase())
    )
      return false;
    return true;
  });

  const headers = {
    source: t('methods.columns.source'),
    ...Object.fromEntries(METHOD_COLUMNS.map((column) => [column, t(`methods.columns.${column}`)])),
  } as Record<'source' | Column, string>;

  const download = () => {
    const blob = new Blob(['﻿', methodsCsv(visible, headers)], { type: 'text/csv;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = `${project.title.replace(/[^\p{L}\p{N}]+/gu, '-').slice(0, 60) || 'skimr'}-methods.csv`;
    link.click();
    URL.revokeObjectURL(url);
  };

  if (methods.isPending) return <Skeleton className="h-72 w-full" />;
  if (methods.isError) {
    return (
      <Alert tone="danger" title={t('methods.load_failed')}>
        {errorMessage(methods.error, t)}
      </Alert>
    );
  }

  return (
    <section aria-labelledby="methods-heading" className="flex flex-col gap-4">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="flex flex-col gap-1">
          <h2 id="methods-heading" className="text-lg font-semibold">
            {t('methods.title')}
          </h2>
          <p className="text-xs text-muted">{t('methods.hint')}</p>
        </div>
        {rows.length > 0 && (
          <Button variant="secondary" onClick={download}>
            <Download aria-hidden="true" className="size-4" />
            {t('methods.export')}
          </Button>
        )}
      </div>

      {isRunning(job) && (
        <p role="status" className="inline-flex items-center gap-2 text-sm text-muted">
          <Loader2 aria-hidden="true" className="size-4 animate-spin motion-reduce:animate-none" />
          {t('methods.refreshing')}
        </p>
      )}

      {rows.length === 0 ? (
        <EmptyState
          icon={Table2}
          title={t('methods.empty_title')}
          description={t('methods.empty_body')}
        />
      ) : (
        <>
          <div className="flex flex-wrap gap-3">
            <Select
              label={t('methods.filter_design')}
              value={design}
              onChange={(event) => setDesign(event.target.value)}
              options={[
                { value: '', label: t('methods.all_designs') },
                ...designs.map((value) => ({ value, label: value })),
              ]}
              className="w-56"
            />
            <Input
              label={t('methods.filter_country')}
              placeholder="GH"
              value={country}
              onChange={(event) => setCountry(event.target.value)}
              className="w-40"
            />
          </div>
          <div className="overflow-x-auto rounded-card border border-border">
            <table className="w-full min-w-[960px] text-sm">
              <caption className="sr-only">{t('methods.title')}</caption>
              <thead className="bg-surface text-xs text-muted">
                <tr>
                  <th
                    scope="col"
                    className="sticky start-0 z-10 bg-surface px-4 py-2.5 text-start font-medium"
                  >
                    {headers.source}
                  </th>
                  {METHOD_COLUMNS.map((column) => (
                    <th key={column} scope="col" className="px-4 py-2.5 text-start font-medium">
                      {headers[column]}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {visible.map((row) => (
                  <tr key={row.source.id} className="align-top">
                    <th
                      scope="row"
                      className="sticky start-0 z-10 max-w-64 bg-bg px-4 py-3 text-start font-normal"
                    >
                      <span className="line-clamp-2 font-medium text-fg">
                        {row.source.title ?? t('sources:table.untitled')}
                      </span>
                      <span className="mt-1 flex flex-wrap items-center gap-1.5">
                        <SourceTypeBadge source={row.source} />
                        {row.status !== 'ok' && (
                          <span className="text-xs text-muted">
                            {t(`methods.status.${row.status}`)}
                          </span>
                        )}
                      </span>
                    </th>
                    {METHOD_COLUMNS.map((column) => (
                      <td key={column} className="max-w-56 px-4 py-3">
                        <Cell cell={row[column]} source={row.source} />
                      </td>
                    ))}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {visible.length === 0 && <p className="text-sm text-muted">{t('methods.no_match')}</p>}
        </>
      )}
    </section>
  );
}

function Cell({ cell, source }: { cell: MethodCell | null | undefined; source: SourceRef }) {
  const { t } = useTranslation('research');
  const panel = useEvidencePanel();
  if (!cell) return <span className="text-subtle">—</span>;
  if (!cell.quote) return <span className="line-clamp-4">{cell.value}</span>;
  const quote = cell.quote;
  return (
    <Tooltip content={<span className="block max-w-xs">“{quote}”</span>}>
      <button
        type="button"
        onClick={() => panel.open({ source, quote, page: cell.page, statement: cell.value })}
        aria-label={t('methods.cell_label', { value: cell.value })}
        className="line-clamp-4 text-start underline decoration-subtle decoration-dotted underline-offset-4 hover:decoration-primary"
      >
        {cell.value}
      </button>
    </Tooltip>
  );
}
