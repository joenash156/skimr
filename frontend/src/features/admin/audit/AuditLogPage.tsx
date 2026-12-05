import { Download, ScrollText } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Card } from '@/components/ui/Card';
import { EmptyState } from '@/components/ui/EmptyState';
import { Input } from '@/components/ui/Input';
import { Skeleton } from '@/components/ui/Skeleton';
import { errorMessage } from '@/lib/api/errors';
import { useAuth } from '@/lib/auth/useAuth';
import { formatDate, formatTime } from '@/lib/format';
import { toastError } from '@/lib/toast';
import { downloadAuditLogCsv, type AuditLogFilters } from '../api';
import { AUDIT_PER_PAGE, useAuditLogs } from '../queries';

const EMPTY: Required<AuditLogFilters> = { actor: '', action: '', target: '', from: '', to: '' };

/** /admin/audit-log (spec 5.4, 11.5): who did what, filterable, with a CSV export. */
export function AuditLogPage() {
  const { t, i18n } = useTranslation('admin');
  const { user: me } = useAuth();
  const [draft, setDraft] = useState(EMPTY);
  const [filters, setFilters] = useState<AuditLogFilters>(EMPTY);
  const [page, setPage] = useState(1);
  const [exporting, setExporting] = useState(false);
  const logs = useAuditLogs(filters, page);
  const total = logs.data?.meta.total ?? 0;
  const pages = Math.max(1, Math.ceil(total / AUDIT_PER_PAGE));

  function apply(event: FormEvent) {
    event.preventDefault();
    setFilters(draft);
    setPage(1);
  }

  function clear() {
    setDraft(EMPTY);
    setFilters(EMPTY);
    setPage(1);
  }

  async function exportCsv() {
    setExporting(true);
    try {
      await downloadAuditLogCsv(filters);
    } catch (error) {
      toastError(error, t, t('audit.export_failed'));
    } finally {
      setExporting(false);
    }
  }

  const field = (key: keyof AuditLogFilters) => ({
    value: draft[key],
    onChange: (event: { target: { value: string } }) =>
      setDraft((current) => ({ ...current, [key]: event.target.value })),
  });

  return (
    <section className="flex flex-col gap-4" aria-labelledby="admin-audit-title">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="flex flex-col gap-1">
          <h2 id="admin-audit-title" className="text-lg font-semibold">
            {t('audit.title')}
          </h2>
          <p className="text-sm text-muted">
            {me?.role === 'super_admin' ? t('audit.description_all') : t('audit.description_own')}
          </p>
        </div>
        <Button variant="secondary" onClick={() => void exportCsv()} loading={exporting}>
          {!exporting && <Download aria-hidden="true" className="size-4" />}
          {t('audit.export')}
        </Button>
      </div>

      <Card padding="sm">
        <form onSubmit={apply} className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5 lg:items-end">
          <Input
            label={t('audit.filters.actor')}
            type="search"
            maxLength={254}
            {...field('actor')}
          />
          <Input
            label={t('audit.filters.action')}
            placeholder="admin.user"
            maxLength={64}
            {...field('action')}
          />
          <Input label={t('audit.filters.from')} type="date" {...field('from')} />
          <Input label={t('audit.filters.to')} type="date" {...field('to')} />
          <div className="flex gap-2">
            <Button type="submit">{t('audit.filters.apply')}</Button>
            <Button type="button" variant="ghost" onClick={clear}>
              {t('audit.filters.clear')}
            </Button>
          </div>
        </form>
      </Card>

      {logs.isPending ? (
        <Skeleton className="h-64 w-full" />
      ) : logs.isError ? (
        <Alert tone="danger">{errorMessage(logs.error, t)}</Alert>
      ) : logs.data.items.length === 0 ? (
        <EmptyState icon={ScrollText} title={t('audit.empty')} />
      ) : (
        <>
          <div className="overflow-x-auto rounded-xl border border-border">
            <table className="w-full min-w-[760px] text-left text-sm">
              <thead className="bg-surface text-xs text-muted">
                <tr>
                  <th scope="col" className="px-3 py-2 font-medium">
                    {t('audit.table.time')}
                  </th>
                  <th scope="col" className="px-3 py-2 font-medium">
                    {t('audit.table.action')}
                  </th>
                  <th scope="col" className="px-3 py-2 font-medium">
                    {t('audit.table.actor')}
                  </th>
                  <th scope="col" className="px-3 py-2 font-medium">
                    {t('audit.table.target')}
                  </th>
                  <th scope="col" className="px-3 py-2 font-medium">
                    {t('audit.table.reason')}
                  </th>
                  <th scope="col" className="px-3 py-2 font-medium">
                    {t('audit.table.ip')}
                  </th>
                </tr>
              </thead>
              <tbody>
                {logs.data.items.map((entry) => (
                  <tr key={entry.id} className="border-t border-border align-top">
                    <td className="px-3 py-2 whitespace-nowrap text-muted">
                      {formatDate(entry.created_at, i18n.language)}{' '}
                      {formatTime(entry.created_at, i18n.language)}
                    </td>
                    <td className="px-3 py-2 font-mono text-xs">{entry.action}</td>
                    <td className="px-3 py-2">
                      {entry.actor ? (
                        <>
                          <div>{entry.actor.name || entry.actor.email}</div>
                          <div className="text-xs text-muted">{entry.actor.email}</div>
                        </>
                      ) : (
                        <span className="text-muted">{t('audit.system')}</span>
                      )}
                    </td>
                    <td className="px-3 py-2 text-xs text-muted">
                      {entry.target_type ? `${entry.target_type} ${entry.target_id ?? ''}` : '—'}
                    </td>
                    <td className="px-3 py-2">{entry.reason ?? '—'}</td>
                    <td className="px-3 py-2 font-mono text-xs text-muted">{entry.ip ?? '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <nav
            aria-label={t('audit.pages')}
            className="flex flex-wrap items-center justify-between gap-3 text-sm"
          >
            <span className="text-muted">{t('audit.page_of', { page, pages })}</span>
            <div className="flex gap-2">
              <Button
                variant="secondary"
                size="sm"
                disabled={page <= 1}
                onClick={() => setPage(page - 1)}
              >
                {t('users.pagination.previous')}
              </Button>
              <Button
                variant="secondary"
                size="sm"
                disabled={page >= pages}
                onClick={() => setPage(page + 1)}
              >
                {t('users.pagination.next')}
              </Button>
            </div>
          </nav>
        </>
      )}
    </section>
  );
}
