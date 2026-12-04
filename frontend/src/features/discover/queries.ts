import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useRefreshSources } from '@/features/sources/queries';
import { usageKeys } from '@/features/usage/queries';
import {
  addWork,
  discover,
  getCitationGraph,
  getCitedBy,
  getReferences,
  getSuggestions,
  suggestQueries,
  type DiscoverParams,
  type QuerySuggestions,
} from './api';

export const discoverKeys = {
  search: (params: DiscoverParams) => ['discover', params] as const,
  suggestions: (projectId: string) => ['suggestions', projectId] as const,
  chase: (projectId: string, sourceId: string, kind: 'references' | 'cited-by') =>
    ['chase', projectId, sourceId, kind] as const,
  graph: (projectId: string) => ['citations', projectId] as const,
};

export function useDiscover(params: DiscoverParams) {
  return useQuery({
    queryKey: discoverKeys.search(params),
    queryFn: () => discover(params),
    enabled: params.q.trim().length >= 2,
    placeholderData: keepPreviousData,
    staleTime: 10 * 60_000,
  });
}

/** Adds a found work, then marks it as added in every cached result list. */
export function useAddWork(projectId: string) {
  const client = useQueryClient();
  const refresh = useRefreshSources(projectId);
  return useMutation({
    mutationFn: (openalexId: string) => addWork(projectId, openalexId),
    onSuccess: () => {
      refresh();
      void client.invalidateQueries({ queryKey: ['discover'] });
      void client.invalidateQueries({ queryKey: ['chase', projectId] });
    },
  });
}

export function useSuggestions(projectId: string) {
  return useQuery({
    queryKey: discoverKeys.suggestions(projectId),
    queryFn: () => getSuggestions(projectId),
  });
}

export function useSuggestQueries(projectId: string) {
  const client = useQueryClient();
  return useMutation({
    mutationFn: () => suggestQueries(projectId),
    onSuccess: (job) => {
      client.setQueryData(
        discoverKeys.suggestions(projectId),
        (current: QuerySuggestions | undefined) => ({
          queries: current?.queries ?? [],
          generated_at: current?.generated_at ?? null,
          job,
        }),
      );
      void client.invalidateQueries({ queryKey: usageKeys.all });
    },
  });
}

export function useChase(
  projectId: string,
  sourceId: string,
  kind: 'references' | 'cited-by',
  enabled: boolean,
) {
  return useQuery({
    queryKey: discoverKeys.chase(projectId, sourceId, kind),
    queryFn: () =>
      kind === 'references' ? getReferences(projectId, sourceId) : getCitedBy(projectId, sourceId),
    enabled,
    staleTime: 10 * 60_000,
  });
}

export function useCitationGraph(projectId: string) {
  return useQuery({
    queryKey: discoverKeys.graph(projectId),
    queryFn: () => getCitationGraph(projectId),
  });
}
