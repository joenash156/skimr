import { api } from '@/lib/api/client';
import type { components } from '@/lib/api/schema';
import type { Job } from '@/features/sources/api';

/** Research endpoint calls (spec 10.2, contract tag "Research", F08-F11). */

export type SourceRef = components['schemas']['SourceRef'];
export type SearchResult = components['schemas']['SearchResult'];
export type Finding = components['schemas']['Finding'];
export type Theme = components['schemas']['Theme'];
export type ThemeRun = components['schemas']['ThemeRun'];
export type MethodRow = components['schemas']['MethodRow'];
export type MethodCell = components['schemas']['MethodCell'];
export type SynthesisSummary = components['schemas']['SynthesisSummary'];
export type Synthesis = components['schemas']['Synthesis'];
export type SynthesisItem = components['schemas']['SynthesisItem'];
export type SynthesisOperation = components['schemas']['SynthesisOperation'];

const base = (projectId: string) => `/projects/${projectId}`;

export async function searchProject(projectId: string, q: string): Promise<SearchResult[]> {
  return (await api.get<{ data: SearchResult[] }>(`${base(projectId)}/search`, { params: { q } }))
    .data.data;
}

export async function getThemes(projectId: string): Promise<ThemeRun> {
  return (await api.get<{ data: ThemeRun }>(`${base(projectId)}/themes`)).data.data;
}

export async function runThemes(projectId: string): Promise<Job> {
  return (await api.post<{ data: { job: Job } }>(`${base(projectId)}/themes`)).data.data.job;
}

export async function updateTheme(
  projectId: string,
  themeId: string,
  body: { name?: string; description?: string | null; merge_with?: string },
): Promise<ThemeRun> {
  return (await api.patch<{ data: ThemeRun }>(`${base(projectId)}/themes/${themeId}`, body)).data
    .data;
}

export async function getMethods(
  projectId: string,
): Promise<{ rows: MethodRow[]; job: Job | null }> {
  return (
    await api.get<{ data: { rows: MethodRow[]; job: Job | null } }>(`${base(projectId)}/methods`)
  ).data.data;
}

export async function listSyntheses(
  projectId: string,
): Promise<{ versions: SynthesisSummary[]; job: Job | null }> {
  return (
    await api.get<{ data: { versions: SynthesisSummary[]; job: Job | null } }>(
      `${base(projectId)}/syntheses`,
    )
  ).data.data;
}

export async function generateSynthesis(projectId: string): Promise<Job> {
  return (await api.post<{ data: { job: Job } }>(`${base(projectId)}/syntheses`)).data.data.job;
}

export async function getSynthesis(projectId: string, synthesisId: string): Promise<Synthesis> {
  return (await api.get<{ data: Synthesis }>(`${base(projectId)}/syntheses/${synthesisId}`)).data
    .data;
}

export async function updateSynthesis(
  projectId: string,
  synthesisId: string,
  operations: SynthesisOperation[],
): Promise<Synthesis> {
  return (
    await api.patch<{ data: Synthesis }>(`${base(projectId)}/syntheses/${synthesisId}`, {
      operations,
    })
  ).data.data;
}
