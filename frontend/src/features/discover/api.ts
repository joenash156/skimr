import { api } from '@/lib/api/client';
import type { components } from '@/lib/api/schema';
import type { AddedSource, Job } from '@/features/sources/api';

/** Find sources (F16, F21): paper search, suggested searches, citation chasing. */

export type Work = components['schemas']['Work'];
export type QuerySuggestions = components['schemas']['QuerySuggestions'];
export type CitationGraph = components['schemas']['CitationGraph'];
export type CitationNode = components['schemas']['CitationNode'];

export interface DiscoverParams {
  q: string;
  project_id?: string | undefined;
  open_access?: boolean;
  page?: number;
}

export async function discover(params: DiscoverParams): Promise<{ items: Work[]; total: number }> {
  const { data } = await api.get<{ data: Work[]; meta: { total: number } }>('/discover', {
    params: {
      q: params.q,
      ...(params.project_id ? { project_id: params.project_id } : {}),
      ...(params.open_access ? { open_access: true } : {}),
      ...(params.page && params.page > 1 ? { page: params.page } : {}),
    },
  });
  return { items: data.data, total: data.meta.total };
}

export async function addWork(
  projectId: string,
  openalexId: string,
): Promise<{ source: AddedSource['source']; job: Job | null }> {
  return (
    await api.post<{ data: { source: AddedSource['source']; job: Job | null } }>(
      `/projects/${projectId}/discover/add`,
      { openalex_id: openalexId },
    )
  ).data.data;
}

export async function getSuggestions(projectId: string): Promise<QuerySuggestions> {
  return (await api.get<{ data: QuerySuggestions }>(`/projects/${projectId}/suggestions/queries`))
    .data.data;
}

export async function suggestQueries(projectId: string): Promise<Job> {
  return (await api.post<{ data: { job: Job } }>(`/projects/${projectId}/suggestions/queries`)).data
    .data.job;
}

export async function getReferences(projectId: string, sourceId: string): Promise<Work[]> {
  return (await api.get<{ data: Work[] }>(`/projects/${projectId}/sources/${sourceId}/references`))
    .data.data;
}

export async function getCitedBy(projectId: string, sourceId: string): Promise<Work[]> {
  return (await api.get<{ data: Work[] }>(`/projects/${projectId}/sources/${sourceId}/cited-by`))
    .data.data;
}

export async function getCitationGraph(projectId: string): Promise<CitationGraph> {
  return (await api.get<{ data: CitationGraph }>(`/projects/${projectId}/citations`)).data.data;
}
