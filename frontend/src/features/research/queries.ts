import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef } from 'react';
import { getJob, type Job } from '@/features/sources/api';
import { JOB_POLL_MS } from '@/features/sources/queries';
import { usageKeys } from '@/features/usage/queries';
import {
  generateSynthesis,
  getMethods,
  getSynthesis,
  getThemes,
  listSyntheses,
  runThemes,
  searchProject,
  updateSynthesis,
  updateTheme,
  type SynthesisOperation,
} from './api';

export const researchKeys = {
  search: (projectId: string, q: string) => ['search', projectId, q] as const,
  themes: (projectId: string) => ['themes', projectId] as const,
  methods: (projectId: string) => ['methods', projectId] as const,
  syntheses: (projectId: string) => ['syntheses', projectId] as const,
  synthesis: (projectId: string, id: string) => ['syntheses', projectId, id] as const,
};

const ACTIVE = new Set<Job['status']>(['queued', 'running']);

export function isRunning(job: Job | null | undefined): job is Job {
  return job !== null && job !== undefined && ACTIVE.has(job.status);
}

/**
 * Polls one project-level job (clustering, synthesis) every 3 seconds while it
 * runs (spec 6.1), and calls `onDone` once when it settles.
 */
export function useWatchedJob(job: Job | null | undefined, onDone: (job: Job) => void) {
  const query = useQuery({
    queryKey: ['jobs', job?.id ?? 'none'],
    queryFn: () => getJob(job?.id ?? ''),
    enabled: isRunning(job),
    initialData: job ?? undefined,
    initialDataUpdatedAt: 0,
    refetchInterval: (state) => (isRunning(state.state.data) ? JOB_POLL_MS : false),
  });
  const current = isRunning(job) ? query.data : job;
  const settled = useRef<string | null>(null);
  useEffect(() => {
    // Fire once, when a job the server still lists as running is seen to finish.
    if (!current || !isRunning(job) || settled.current === current.id) return;
    if (current.status === 'queued' || current.status === 'running') return;
    settled.current = current.id;
    onDone(current);
  }, [current, job, onDone]);
  return current ?? null;
}

export function useSearch(projectId: string, q: string) {
  return useQuery({
    queryKey: researchKeys.search(projectId, q),
    queryFn: () => searchProject(projectId, q),
    enabled: q.trim().length >= 2,
    staleTime: 5 * 60_000,
  });
}

export function useThemes(projectId: string) {
  return useQuery({
    queryKey: researchKeys.themes(projectId),
    queryFn: () => getThemes(projectId),
  });
}

export function useRunThemes(projectId: string) {
  const client = useQueryClient();
  return useMutation({
    mutationFn: () => runThemes(projectId),
    onSuccess: (job) => {
      client.setQueryData(
        researchKeys.themes(projectId),
        (run: Awaited<ReturnType<typeof getThemes>> | undefined) => (run ? { ...run, job } : run),
      );
      void client.invalidateQueries({ queryKey: usageKeys.all });
    },
  });
}

export function useUpdateTheme(projectId: string) {
  const client = useQueryClient();
  return useMutation({
    mutationFn: (input: { themeId: string; name?: string; merge_with?: string }) => {
      const { themeId, ...body } = input;
      return updateTheme(projectId, themeId, body);
    },
    onSuccess: (run) => client.setQueryData(researchKeys.themes(projectId), run),
  });
}

export function useMethods(projectId: string) {
  return useQuery({
    queryKey: researchKeys.methods(projectId),
    queryFn: () => getMethods(projectId),
  });
}

export function useSyntheses(projectId: string) {
  return useQuery({
    queryKey: researchKeys.syntheses(projectId),
    queryFn: () => listSyntheses(projectId),
  });
}

export function useSynthesis(projectId: string, id: string | undefined) {
  return useQuery({
    queryKey: researchKeys.synthesis(projectId, id ?? ''),
    queryFn: () => getSynthesis(projectId, id ?? ''),
    enabled: Boolean(id),
  });
}

export function useGenerateSynthesis(projectId: string) {
  const client = useQueryClient();
  return useMutation({
    mutationFn: () => generateSynthesis(projectId),
    onSuccess: (job) => {
      client.setQueryData(
        researchKeys.syntheses(projectId),
        (list: Awaited<ReturnType<typeof listSyntheses>> | undefined) =>
          list ? { ...list, job } : { versions: [], job },
      );
      void client.invalidateQueries({ queryKey: usageKeys.all });
    },
  });
}

export function useUpdateSynthesis(projectId: string, id: string) {
  const client = useQueryClient();
  return useMutation({
    mutationFn: (operations: SynthesisOperation[]) => updateSynthesis(projectId, id, operations),
    onSuccess: (synthesis) => client.setQueryData(researchKeys.synthesis(projectId, id), synthesis),
  });
}
