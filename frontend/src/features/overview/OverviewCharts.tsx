import { useTranslation } from 'react-i18next';
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { Card } from '@/components/ui/Card';
import type { Overview } from '@/features/usage/queries';

/*
 * The Overview charts (loaded on demand: recharts is large). Both are one
 * series in Skimr's teal, so no legend or categorical palette is needed: the
 * card title names the series. Marks are thin with 4 px rounded data ends,
 * the grid is recessive, and every chart has a hover tooltip and a table for
 * screen readers (the dataviz rules).
 */

const TICK = { fill: 'var(--text-muted)', fontSize: 11 };

interface ChartTooltipProps {
  active?: boolean | undefined;
  payload?: readonly { value?: unknown }[] | undefined;
  label?: unknown;
  unit: (n: number) => string;
}

function ChartTooltip({ active, payload, label, unit }: ChartTooltipProps) {
  const first = payload?.[0];
  if (!active || !first) return null;
  return (
    <div className="rounded-lg border border-border bg-bg px-3 py-2 text-xs shadow-popover">
      <p className="font-medium text-fg">{String(label ?? '')}</p>
      <p className="text-muted">{unit(Number(first.value ?? 0))}</p>
    </div>
  );
}

export function SourcesPerDayChart({ data }: { data: Overview['sources_per_day'] }) {
  const { t, i18n } = useTranslation('overview');
  const short = new Intl.DateTimeFormat(i18n.language, { day: 'numeric', month: 'short' });
  const rows = data.map((point) => ({
    ...point,
    label: short.format(new Date(`${point.day}T00:00:00Z`)),
  }));
  const total = data.reduce((sum, point) => sum + point.count, 0);

  return (
    <Card className="flex flex-col gap-3">
      <div className="flex items-baseline justify-between gap-3">
        <h2 className="text-sm font-semibold">{t('charts.per_day_title')}</h2>
        <span className="text-xs text-muted">{t('charts.per_day_total', { count: total })}</span>
      </div>
      <div className="h-48" aria-hidden="true">
        <ResponsiveContainer width="100%" height="100%">
          <BarChart
            data={rows}
            margin={{ top: 4, right: 4, bottom: 0, left: -24 }}
            barCategoryGap={2}
          >
            <CartesianGrid vertical={false} stroke="var(--border)" strokeDasharray="0" />
            <XAxis dataKey="label" tick={TICK} tickLine={false} axisLine={false} interval={6} />
            <YAxis allowDecimals={false} tick={TICK} tickLine={false} axisLine={false} width={40} />
            <Tooltip
              cursor={{ fill: 'var(--surface-2)' }}
              content={(props) => (
                <ChartTooltip
                  active={props.active}
                  payload={props.payload}
                  label={props.label}
                  unit={(n) => t('charts.sources', { count: n })}
                />
              )}
            />
            <Bar dataKey="count" fill="var(--primary)" radius={[4, 4, 0, 0]} maxBarSize={14} />
          </BarChart>
        </ResponsiveContainer>
      </div>
      <table className="sr-only">
        <caption>{t('charts.per_day_title')}</caption>
        <tbody>
          {rows
            .filter((row) => row.count > 0)
            .map((row) => (
              <tr key={row.day}>
                <th scope="row">{row.label}</th>
                <td>{row.count}</td>
              </tr>
            ))}
        </tbody>
      </table>
    </Card>
  );
}

export function SourcesByTypeChart({ data }: { data: Overview['sources_by_type'] }) {
  const { t } = useTranslation(['overview', 'sources']);
  const rows = data.map((entry) => ({ ...entry, label: t(`sources:type.${entry.kind}`) }));

  return (
    <Card className="flex flex-col gap-3">
      <h2 className="text-sm font-semibold">{t('charts.by_type_title')}</h2>
      {rows.length === 0 ? (
        <p className="flex h-48 items-center justify-center text-sm text-muted">
          {t('charts.empty')}
        </p>
      ) : (
        <div className="h-48" aria-hidden="true">
          <ResponsiveContainer width="100%" height="100%">
            <BarChart
              data={rows}
              layout="vertical"
              margin={{ top: 0, right: 12, bottom: 0, left: 0 }}
              barCategoryGap={6}
            >
              <CartesianGrid horizontal={false} stroke="var(--border)" />
              <XAxis
                type="number"
                allowDecimals={false}
                tick={TICK}
                tickLine={false}
                axisLine={false}
              />
              <YAxis
                type="category"
                dataKey="label"
                tick={TICK}
                tickLine={false}
                axisLine={false}
                width={104}
              />
              <Tooltip
                cursor={{ fill: 'var(--surface-2)' }}
                content={(props) => (
                  <ChartTooltip
                    active={props.active}
                    payload={props.payload}
                    label={props.label}
                    unit={(n) => t('charts.sources', { count: n })}
                  />
                )}
              />
              <Bar dataKey="count" fill="var(--primary)" radius={[0, 4, 4, 0]} maxBarSize={16} />
            </BarChart>
          </ResponsiveContainer>
        </div>
      )}
      <table className="sr-only">
        <caption>{t('charts.by_type_title')}</caption>
        <tbody>
          {rows.map((row) => (
            <tr key={row.kind}>
              <th scope="row">{row.label}</th>
              <td>{row.count}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </Card>
  );
}
