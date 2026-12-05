import { lazy, Suspense, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Alert } from '@/components/ui/Alert';
import { Card } from '@/components/ui/Card';
import { Select } from '@/components/ui/Select';
import { Skeleton } from '@/components/ui/Skeleton';
import { errorMessage } from '@/lib/api/errors';
import { useAdminStats } from '../queries';

const SignupsChart = lazy(async () => ({
  default: (await import('./SignupsChart')).SignupsChart,
}));

type Days = 7 | 30 | 90;
const PERIODS: Days[] = [7, 30, 90];

/** /admin/stats (spec 5.4, F12): totals, sign-ups, sources, AI calls and job failures. */
export function AdminStatsPage() {
  const { t, i18n } = useTranslation('admin');
  const [days, setDays] = useState<Days>(30);
  const stats = useAdminStats(days);
  const number = new Intl.NumberFormat(i18n.language);
  const percent = new Intl.NumberFormat(i18n.language, {
    style: 'percent',
    maximumFractionDigits: 1,
  });

  return (
    <section className="flex flex-col gap-4" aria-labelledby="admin-stats-title">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="flex flex-col gap-1">
          <h2 id="admin-stats-title" className="text-lg font-semibold">
            {t('stats.title')}
          </h2>
          <p className="text-sm text-muted">{t('stats.description')}</p>
        </div>
        <Select
          label={t('stats.period')}
          value={String(days)}
          onChange={(event) => setDays(Number(event.target.value) as Days)}
          options={PERIODS.map((value) => ({
            value: String(value),
            label: t('stats.last_days', { count: value }),
          }))}
        />
      </div>

      {stats.isPending ? (
        <Skeleton className="h-64 w-full" />
      ) : stats.isError ? (
        <Alert tone="danger">{errorMessage(stats.error, t)}</Alert>
      ) : (
        <>
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <Tile label={t('stats.totals.users')} value={number.format(stats.data.totals.users)} />
            <Tile
              label={t('stats.totals.new_users')}
              value={number.format(stats.data.totals.new_users)}
            />
            <Tile
              label={t('stats.totals.projects')}
              value={number.format(stats.data.totals.projects)}
            />
            <Tile
              label={t('stats.totals.sources')}
              value={number.format(stats.data.totals.sources)}
            />
          </div>

          <Card className="flex flex-col gap-3">
            <h3 className="text-sm font-semibold">{t('stats.signups_title')}</h3>
            <Suspense fallback={<Skeleton className="h-56 w-full" />}>
              <SignupsChart data={stats.data.signups_per_day} />
            </Suspense>
          </Card>

          <div className="grid gap-4 lg:grid-cols-2">
            <Card className="flex flex-col gap-3">
              <h3 className="text-sm font-semibold">{t('stats.sources_title')}</h3>
              <Table
                empty={t('stats.empty')}
                head={[t('stats.type'), t('stats.ready'), t('stats.failed')]}
                rows={stats.data.sources_by_type.map((row) => [
                  t(`stats.types.${row.type}`),
                  number.format(row.ready),
                  number.format(row.failed),
                ])}
              />
            </Card>
            <Card className="flex flex-col gap-3">
              <h3 className="text-sm font-semibold">{t('stats.ai_title')}</h3>
              <Table
                empty={t('stats.empty')}
                head={[t('stats.provider'), t('stats.ok'), t('stats.fallback'), t('stats.failed')]}
                rows={stats.data.ai_calls_by_provider.map((row) => [
                  row.provider,
                  number.format(row.ok),
                  number.format(row.fallback),
                  number.format(row.failed),
                ])}
              />
            </Card>
          </div>

          <Card className="flex flex-col gap-1">
            <h3 className="text-sm font-semibold">{t('stats.jobs_title')}</h3>
            <p className="text-2xl font-semibold tabular-nums">
              {percent.format(stats.data.jobs.failure_rate)}
            </p>
            <p className="text-sm text-muted">
              {t('stats.jobs_summary', {
                failed: number.format(stats.data.jobs.failed),
                total: number.format(stats.data.jobs.total),
              })}
            </p>
          </Card>
        </>
      )}
    </section>
  );
}

function Tile({ label, value }: { label: string; value: string }) {
  return (
    <Card padding="sm" className="flex flex-col gap-1">
      <span className="text-xs text-muted">{label}</span>
      <span className="text-2xl font-semibold tabular-nums">{value}</span>
    </Card>
  );
}

function Table({ head, rows, empty }: { head: string[]; rows: ReactNode[][]; empty: string }) {
  if (rows.length === 0) return <p className="text-sm text-muted">{empty}</p>;
  return (
    <table className="w-full text-left text-sm">
      <thead className="text-xs text-muted">
        <tr>
          {head.map((label, index) => (
            <th
              key={label}
              scope="col"
              className={index === 0 ? 'py-1 font-medium' : 'py-1 text-right font-medium'}
            >
              {label}
            </th>
          ))}
        </tr>
      </thead>
      <tbody>
        {rows.map((cells, rowIndex) => (
          <tr key={rowIndex} className="border-t border-border">
            {cells.map((cell, index) =>
              index === 0 ? (
                <th key={index} scope="row" className="py-1.5 font-normal">
                  {cell}
                </th>
              ) : (
                <td key={index} className="py-1.5 text-right tabular-nums">
                  {cell}
                </td>
              ),
            )}
          </tr>
        ))}
      </tbody>
    </table>
  );
}
