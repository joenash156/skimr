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
