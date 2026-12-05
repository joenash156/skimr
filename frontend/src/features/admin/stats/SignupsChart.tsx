import { useTranslation } from 'react-i18next';
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import type { AdminStats } from '../api';

/*
 * Sign-ups per day (loaded on demand: recharts is large). One series in the
 * accent colour, so the card title names it and no legend is needed; the
 * same rows sit in a screen-reader table, as on the Overview charts.
 */

const TICK = { fill: 'var(--text-muted)', fontSize: 11 };

export function SignupsChart({ data }: { data: AdminStats['signups_per_day'] }) {
  const { t, i18n } = useTranslation('admin');
  const short = new Intl.DateTimeFormat(i18n.language, {
    day: 'numeric',
    month: 'short',
    timeZone: 'UTC',
  });
  const rows = data.map((point) => ({
    ...point,
    label: short.format(new Date(`${point.day}T00:00:00Z`)),
  }));

  return (
    <>
      <div className="h-56" aria-hidden="true">
        <ResponsiveContainer width="100%" height="100%">
          <BarChart
            data={rows}
            margin={{ top: 4, right: 4, bottom: 0, left: -24 }}
            barCategoryGap={2}
          >
            <CartesianGrid vertical={false} stroke="var(--border)" />
            <XAxis
              dataKey="label"
              tick={TICK}
              tickLine={false}
              axisLine={false}
              interval={Math.max(0, Math.ceil(rows.length / 7) - 1)}
            />
            <YAxis allowDecimals={false} tick={TICK} tickLine={false} axisLine={false} width={40} />
            <Tooltip
              cursor={{ fill: 'var(--surface-2)' }}
              content={(props) => {
                const first = props.payload?.[0];
                if (!props.active || !first) return null;
                return (
                  <div className="rounded-lg border border-border bg-bg px-3 py-2 text-xs shadow-popover">
                    <p className="font-medium text-fg">{String(props.label ?? '')}</p>
                    <p className="text-muted">
                      {t('stats.signups', { count: Number(first.value ?? 0) })}
                    </p>
                  </div>
                );
              }}
            />
            <Bar dataKey="count" fill="var(--primary)" radius={[4, 4, 0, 0]} maxBarSize={14} />
          </BarChart>
        </ResponsiveContainer>
      </div>
      <table className="sr-only">
        <caption>{t('stats.signups_title')}</caption>
        <tbody>
          {rows.map((row) => (
            <tr key={row.day}>
              <th scope="row">{row.label}</th>
              <td>{row.count}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </>
  );
}
