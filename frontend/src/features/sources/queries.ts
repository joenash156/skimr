import { useMutation, useQueries, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef } from 'react';
import { projectKeys } from '@/features/projects/queries';
import { usageKeys } from '@/features/usage/queries';
import {
  deleteSource,
  getJob,
  listSources,
  retrySource,
  updateSource,
  warmUpAi,
  type Job,
  type Source,
  type SourceMetadataInput,
} from './api';

export const sourceKeys = {
  all: ['sources'] as const,
  list: (projectId: string) => [...sourceKeys.all, projectId] as const,
  job: (jobId: string) => ['jobs', jobId] as const,
};

/** Spec 6.1 step 3: the app polls a running job every 3 seconds. */
export const JOB_POLL_MS = 3000;

const ACTIVE_JOB = new Set<Job['status']>(['queued', 'running']);

export function isActive(source: Source): boolean {
  return source.job !== null && source.job !== undefined && ACTIVE_JOB.has(source.job.status);
}

export function useSources(projectId: string) {
  return useQuery({ queryKey: sourceKeys.list(projectId), queryFn: () => listSources(projectId) });
}

/**
 * Polls every unfinished job of these sources. The server only moves a job
 * forward when it is asked (GET /jobs/{id}), so this is what drives
 * processing. When a job finishes, the source list, the project's counts and
 * the quota meters are refreshed.
 *
 * @returns the latest known state of each polled job, by job id
 */
export function useJobPolling(projectId: string, sources: readonly Source[] | undefined) {
  const client = useQueryClient();
  const active = (sources ?? []).filter(isActive).map((source) => source.job as Job);

  const results = useQueries({
    queries: active.map((job) => ({
      queryKey: sourceKeys.job(job.id),
      queryFn: () => getJob(job.id),
      initialData: job,
      // Seed data is stale at once, so the first poll goes out straight away.
      initialDataUpdatedAt: 0,
      refetchInterval: (query: { state: { data?: Job } }) =>
        query.state.data && ACTIVE_JOB.has(query.state.data.status) ? JOB_POLL_MS : false,
      refetchIntervalInBackground: false,
    })),
  });

  const finished = results
    .map((result) => result.data)
    .filter((job): job is Job => job !== undefined && !ACTIVE_JOB.has(job.status))
    .map((job) => job.id)
    .join(',');
  const lastFinished = useRef('');
  useEffect(() => {
    if (finished === '' || finished === lastFinished.current) return;
    lastFinished.current = finished;
    void client.invalidateQueries({ queryKey: sourceKeys.list(projectId) });
    void client.invalidateQueries({ queryKey: projectKeys.all });
    void client.invalidateQueries({ queryKey: usageKeys.all });
  }, [finished, client, projectId]);

  const jobs = new Map<string, Job>();
  for (const result of results) if (result.data) jobs.set(result.data.id, result.data);
  return jobs;
}

/** After adding, retrying or deleting: refresh the list and everything counted from it. */
export function useRefreshSources(projectId: string) {
  const client = useQueryClient();
  return () => {
    void client.invalidateQueries({ queryKey: sourceKeys.list(projectId) });
    void client.invalidateQueries({ queryKey: projectKeys.all });
    void client.invalidateQueries({ queryKey: usageKeys.all });
  };
}

export function useUpdateSource(projectId: string, sourceId: string) {
  const refresh = useRefreshSources(projectId);
  return useMutation({
    mutationFn: (body: SourceMetadataInput) => updateSource(projectId, sourceId, body),
    onSuccess: refresh,
  });
}

export function useDeleteSource(projectId: string) {
  const refresh = useRefreshSources(projectId);
  return useMutation({
    mutationFn: (sourceId: string) => deleteSource(projectId, sourceId),
    onSuccess: refresh,
  });
}

export function useRetrySource(projectId: string) {
  const refresh = useRefreshSources(projectId);
  return useMutation({
    mutationFn: (sourceId: string) => retrySource(projectId, sourceId),
    onSuccess: refresh,
  });
}

/**
 * GET /ai/warmup when a project opens (spec 21: the free AI host sleeps).
 * Asks again every 5 seconds until it answers ready.
 */
export function useAiWarmup() {
  return useQuery({
    queryKey: ['ai', 'warmup'],
    queryFn: warmUpAi,
    staleTime: 5 * 60_000,
    refetchInterval: (query) => (query.state.data === false ? 5000 : false),
  });
}
