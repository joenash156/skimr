import { Search, Users } from 'lucide-react';
import { useReducer, useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Alert } from '@/components/ui/Alert';
import { Badge } from '@/components/ui/Badge';
import { Button } from '@/components/ui/Button';
import { Card } from '@/components/ui/Card';
import { EmptyState } from '@/components/ui/EmptyState';
import { Input } from '@/components/ui/Input';
import { Select } from '@/components/ui/Select';
import { Skeleton } from '@/components/ui/Skeleton';
import { errorMessage } from '@/lib/api/errors';
import { useAuth } from '@/lib/auth/useAuth';
import { DEFAULT_LANGUAGE, isSupportedLanguage } from '@/lib/i18n';
import { useAdminUsers } from '../queries';
import {
  initialAdminUsersListState,
  reduceAdminUsersListState,
  toAdminUsersQuery,
} from './adminUsersListState';
import type { AdminUserRole, AdminUserStatus } from './adminUsersMock';
import { toAdminUsersListContentViewModel } from './adminUsersPresentation';

const STATUSES: AdminUserStatus[] = [
  'pending_verification',
  'active',
  'invited',
  'suspended',
  'deleted',
];
const ROLES: AdminUserRole[] = ['user', 'admin', 'super_admin'];

export const STATUS_TONE: Record<AdminUserStatus, 'neutral' | 'success' | 'warning' | 'danger'> = {
  pending_verification: 'warning',
  active: 'success',
  invited: 'neutral',
  suspended: 'danger',
  deleted: 'neutral',
};

/** /admin/users (spec 5.4, F12): search, filter and page through accounts. */
export function AdminUsersPage() {
  const { t, i18n } = useTranslation('admin');
  const { user: me } = useAuth();
  const locale = isSupportedLanguage(i18n.language) ? i18n.language : DEFAULT_LANGUAGE;
  const [state, dispatch] = useReducer(reduceAdminUsersListState, {
    ...initialAdminUsersListState,
    perPage: 20,
  });
  const [search, setSearch] = useState(state.search);
  const users = useAdminUsers(toAdminUsersQuery(state));
  const content = toAdminUsersListContentViewModel({
    isLoading: users.isPending,
    errorMessage: users.error ? errorMessage(users.error, t) : null,
    data: users.data ?? null,
    locale,
  });
  // Admins only ever see role=user accounts, so the role filter is for super admins.
  const isSuper = me?.role === 'super_admin';

  function submit(event: FormEvent) {
    event.preventDefault();
    dispatch({ type: 'search_changed', value: search.trim() });
  }

  return (
    <section className="flex flex-col gap-4" aria-labelledby="admin-users-title">
      <div className="flex flex-col gap-1">
        <h2 id="admin-users-title" className="text-lg font-semibold">
          {t('users.title')}
        </h2>
        <p className="text-sm text-muted">{t('users.description')}</p>
      </div>

      <Card padding="sm" className="flex flex-col gap-3 lg:flex-row lg:items-end">
        <form onSubmit={submit} role="search" className="flex flex-1 items-end gap-2">
          <Input
            label={t('users.search.label')}
            placeholder={t('users.search.placeholder')}
            value={search}
            onChange={(event) => setSearch(event.target.value)}
            className="flex-1"
            type="search"
            maxLength={100}
          />
          <Button type="submit" variant="secondary">
            <Search aria-hidden="true" className="size-4" />
            {t('users.search.submit')}
          </Button>
        </form>
        <Select
          label={t('users.filters.status')}
          value={state.status ?? ''}
          onChange={(event) =>
            dispatch({
              type: 'status_changed',
              value: (event.target.value || null) as AdminUserStatus | null,
            })
          }
          options={[
            { value: '', label: t('users.filters.allStatuses') },
            ...STATUSES.map((status) => ({ value: status, label: t(`users.status.${status}`) })),
          ]}
        />
        {isSuper && (
          <Select
            label={t('users.filters.role')}
            value={state.role ?? ''}
            onChange={(event) =>
              dispatch({
                type: 'role_changed',
                value: (event.target.value || null) as AdminUserRole | null,
              })
            }
            options={[
              { value: '', label: t('users.filters.allRoles') },
              ...ROLES.map((role) => ({ value: role, label: t(`users.role.${role}`) })),
            ]}
          />
        )}
        <Select
          label={t('users.sort.label')}
          value={state.sortDirection}
          onChange={(event) =>
            dispatch({
              type: 'sort_direction_changed',
              value: event.target.value === 'asc' ? 'asc' : 'desc',
            })
          }
          options={[
            { value: 'desc', label: t('users.sort.newestFirst') },
            { value: 'asc', label: t('users.sort.oldestFirst') },
          ]}
        />
      </Card>

      {content.kind === 'loading' ? (
        <div className="flex flex-col gap-2">
          {Array.from({ length: 5 }, (_, index) => (
            <Skeleton key={index} className="h-12 w-full" />
          ))}
        </div>
      ) : content.kind === 'error' ? (
        <Alert tone="danger">{content.message ?? t(content.fallbackTranslationKey)}</Alert>
      ) : content.kind === 'empty' ? (
        <EmptyState icon={Users} title={t('users.empty')} />
      ) : (
        <>
          {content.refreshError && <Alert tone="danger">{content.refreshError}</Alert>}
          <div className="overflow-x-auto rounded-xl border border-border">
            <table className="w-full min-w-[720px] text-left text-sm">
              <thead className="bg-surface text-xs text-muted">
                <tr>
                  <th scope="col" className="px-3 py-2 font-medium">
                    {t('users.table.name')}
                  </th>
                  <th scope="col" className="px-3 py-2 font-medium">
                    {t('users.table.status')}
                  </th>
                  <th scope="col" className="px-3 py-2 font-medium">
                    {t('users.table.verified')}
                  </th>
                  <th scope="col" className="px-3 py-2 text-right font-medium">
                    {t('users.table.projects')}
                  </th>
                  <th scope="col" className="px-3 py-2 text-right font-medium">
                    {t('users.table.sources')}
                  </th>
                  <th scope="col" className="px-3 py-2 font-medium">
                    {t('users.table.lastLogin')}
                  </th>
                </tr>
              </thead>
              <tbody>
                {content.rows.map((row) => {
                  const status = users.data?.items.find((item) => item.id === row.id)?.status;
                  return (
                    <tr key={row.id} className="border-t border-border">
                      <td className="px-3 py-2">
                        <Link
                          to={row.id}
                          className="font-medium text-fg underline-offset-2 hover:underline"
                        >
                          {row.displayName}
                        </Link>
                        <div className="text-xs text-muted">{row.email}</div>
                        {isSuper && (
                          <div className="text-xs text-muted">{t(row.roleTranslationKey)}</div>
                        )}
                      </td>
                      <td className="px-3 py-2">
                        <Badge tone={status ? STATUS_TONE[status] : 'neutral'}>
                          {t(row.statusTranslationKey)}
                        </Badge>
                      </td>
                      <td className="px-3 py-2 text-muted">{t(row.verificationTranslationKey)}</td>
                      <td className="px-3 py-2 text-right tabular-nums">{row.projectCount}</td>
                      <td className="px-3 py-2 text-right tabular-nums">{row.sourceCount}</td>
                      <td className="px-3 py-2 text-muted">
                        {row.lastLoginAt ?? t('users.table.noLastLogin')}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
          <nav
            aria-label={t('users.pagination.label')}
            className="flex flex-wrap items-center justify-between gap-3 text-sm"
          >
            <span className="text-muted">
              {t('users.pagination.summary', {
                start: content.pagination.start,
                end: content.pagination.end,
                total: content.pagination.total,
              })}
            </span>
            <div className="flex gap-2">
              <Button
                variant="secondary"
                size="sm"
                disabled={!content.pagination.hasPrevious}
                onClick={() => dispatch({ type: 'page_changed', value: state.page - 1 })}
              >
                {t('users.pagination.previous')}
              </Button>
              <Button
                variant="secondary"
                size="sm"
                disabled={!content.pagination.hasNext}
                onClick={() => dispatch({ type: 'page_changed', value: state.page + 1 })}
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
