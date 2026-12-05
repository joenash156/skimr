import { api } from '@/lib/api/client';
import type { components } from '@/lib/api/schema';
import type {
  AdminUserAction,
  AdminUserDetail,
  AdminUsersPage,
  AdminUsersQuery,
  AdminUserSummary,
} from './users/adminUsersMock';

/**
 * Admin console calls (spec 5.4, F12, contract tag "Admin"). The API speaks
 * snake_case; the users screens use P5's camelCase types from
 * users/adminUsersMock.ts, so users are mapped on the way in.
 */

type ApiAdminUser = components['schemas']['AdminUser'];
type ApiAdminUserDetail = components['schemas']['AdminUserDetail'];
type Pagination = components['schemas']['Pagination'];
export type AdminStats = components['schemas']['AdminStats'];
export type AuditLogEntry = components['schemas']['AuditLogEntry'];

export interface AdminUserDetailWithUsage extends AdminUserDetail {
  usage: {
    aiCallsThisMonth: number;
    aiCallsToday: number;
    aiCallsLimit: number;
    storageBytes: number;
    storageLimitBytes: number;
  };
}

export type AdminAccount = components['schemas']['AdminAccount'];
export type AdminInvite = components['schemas']['AdminInvite'];
export type AdminSettings = components['schemas']['AdminSettings'];
export type AdminSettingsUpdate = components['schemas']['AdminSettingsUpdate'];
export type AdminAccountAction = 'resend' | 'suspend' | 'reactivate' | 'delete' | 'demote';

export function toSummary(user: ApiAdminUser): AdminUserSummary {
  return {
    id: user.id,
    firstName: user.first_name,
    lastName: user.last_name,
    otherNames: user.other_names,
    email: user.email,
    role: user.role,
    status: user.status,
    emailVerified: user.email_verified,
    projectCount: user.project_count,
    sourceCount: user.source_count,
    createdAt: user.created_at,
    lastLoginAt: user.last_login_at,
  };
}

export function toDetail(user: ApiAdminUserDetail): AdminUserDetailWithUsage {
  return {
    ...toSummary(user),
    phone: user.phone,
    institution: user.institution,
    discipline: user.discipline,
    usage: {
      aiCallsThisMonth: user.usage.ai_calls_this_month,
      aiCallsToday: user.usage.ai_calls_today,
      aiCallsLimit: user.usage.ai_calls_limit,
      storageBytes: user.usage.storage_bytes,
      storageLimitBytes: user.usage.storage_limit_bytes,
    },
    activity: user.activity.map((entry) => ({
      id: entry.id,
      type: entry.type,
      actorRole: entry.actor_role,
      createdAt: entry.created_at,
      ...(entry.reason === null ? {} : { reason: entry.reason }),
    })),
  };
}

/** P5's action names use underscores; the API's path segments use hyphens. */
export const ACTION_PATH: Record<AdminUserAction, string> = {
  suspend: 'suspend',
  reactivate: 'reactivate',
  delete: 'delete',
  reset_quota: 'reset-quota',
  resend_verification: 'resend-verification',
};

export async function listAdminUsers(query: AdminUsersQuery): Promise<AdminUsersPage> {
  const { data } = await api.get<{ data: ApiAdminUser[]; meta: Pagination }>('/admin/users', {
    params: {
      page: query.page,
      per_page: query.perPage,
      q: query.search,
      status: query.status,
      role: query.role,
      sort: query.sortDirection === 'asc' ? 'oldest' : 'newest',
    },
  });
  return {
    items: data.data.map(toSummary),
    page: data.meta.page,
    perPage: data.meta.per_page,
    total: data.meta.total,
  };
}

export async function getAdminUser(id: string): Promise<AdminUserDetailWithUsage> {
  return toDetail((await api.get<{ data: ApiAdminUserDetail }>(`/admin/users/${id}`)).data.data);
}

export async function actOnUser(
  id: string,
  action: AdminUserAction,
  reason: string,
): Promise<AdminUserDetailWithUsage> {
  const { data } = await api.post<{ data: ApiAdminUserDetail }>(
    `/admin/users/${id}/${ACTION_PATH[action]}`,
    { reason },
  );
  return toDetail(data.data);
}

export async function getAdminStats(days: 7 | 30 | 90): Promise<AdminStats> {
  return (await api.get<{ data: AdminStats }>('/admin/stats', { params: { days } })).data.data;
}

export interface AuditLogFilters {
  actor?: string | undefined;
  action?: string | undefined;
  target?: string | undefined;
  from?: string | undefined;
  to?: string | undefined;
}

export interface AuditLogPage {
  items: AuditLogEntry[];
  meta: Pagination;
}

function auditParams(filters: AuditLogFilters): Record<string, string> {
  const params: Record<string, string> = {};
  for (const [key, value] of Object.entries(filters)) {
    const text = typeof value === 'string' ? value.trim() : '';
    if (text !== '') params[key] = text;
  }
  return params;
}

export async function listAuditLogs(
  filters: AuditLogFilters,
  page: number,
  perPage: number,
): Promise<AuditLogPage> {
  const { data } = await api.get<{ data: AuditLogEntry[]; meta: Pagination }>('/admin/audit-logs', {
    params: { ...auditParams(filters), page, per_page: perPage },
  });
  return { items: data.data, meta: data.meta };
}

/** The CSV comes through the API client (it needs the bearer token), then saves as a file. */
export async function downloadAuditLogCsv(filters: AuditLogFilters): Promise<void> {
  const { data } = await api.get<Blob>('/admin/audit-logs/export', {
    params: auditParams(filters),
    responseType: 'blob',
  });
  const url = URL.createObjectURL(data);
  const link = document.createElement('a');
  link.href = url;
  link.download = 'audit-log.csv';
  document.body.append(link);
  link.click();
  link.remove();
  URL.revokeObjectURL(url);
}

export async function listAdmins(): Promise<AdminAccount[]> {
  return (await api.get<{ data: AdminAccount[] }>('/admin/admins')).data.data;
}

export async function inviteAdmin(body: AdminInvite): Promise<AdminAccount> {
  return (await api.post<{ data: AdminAccount }>('/admin/admins', body)).data.data;
}

export async function actOnAdmin(
  id: string,
  action: AdminAccountAction,
  reason: string,
): Promise<AdminAccount> {
  return (await api.post<{ data: AdminAccount }>(`/admin/admins/${id}/${action}`, { reason })).data
    .data;
}

export async function getSettings(): Promise<AdminSettings> {
  return (await api.get<{ data: AdminSettings }>('/admin/settings')).data.data;
}

export async function updateSettings(body: AdminSettingsUpdate): Promise<AdminSettings> {
  return (await api.patch<{ data: AdminSettings }>('/admin/settings', body)).data.data;
}
