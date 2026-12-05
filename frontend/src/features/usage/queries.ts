import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api/client';
import type { components } from '@/lib/api/schema';

/** GET /me/usage: the quota meters (spec 6.6, F20). */

export type Usage = components['schemas']['Usage'];
export type UsageMeter = components['schemas']['UsageMeter'];

export const usageKeys = { all: ['usage'] as const };

export async function getUsage(): Promise<Usage> {
  return (await api.get<{ data: Usage }>('/me/usage')).data.data;
}

export function useUsage() {
  return useQuery({ queryKey: usageKeys.all, queryFn: getUsage });
}

/** GET /me/overview: the Overview page's numbers and charts. */
export type Overview = components['schemas']['Overview'];

export const overviewKeys = { all: ['overview'] as const };

export async function getOverview(): Promise<Overview> {
  return (await api.get<{ data: Overview }>('/me/overview')).data.data;
}

export function useOverview() {
  return useQuery({ queryKey: overviewKeys.all, queryFn: getOverview });
}
