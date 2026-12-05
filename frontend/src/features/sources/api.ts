import type { AxiosProgressEvent } from 'axios';
import { api } from '@/lib/api/client';
import type { components, paths } from '@/lib/api/schema';

/** Source endpoint calls (spec 10.2, contract tags "Sources" and "Jobs"). */

export type Source = components['schemas']['Source'];
export type SourceType = components['schemas']['SourceType'];
export type SourceStatus = components['schemas']['SourceStatus'];
export type WorkType = components['schemas']['WorkType'];
export type Author = components['schemas']['Author'];
export type SourceMetadataInput = components['schemas']['SourceMetadataInput'];
export type SourceFile = components['schemas']['SourceFile'];
export type Job = components['schemas']['Job'];
export type ListSourcesParams = NonNullable<
  paths['/projects/{projectId}/sources']['get']['parameters']['query']
>;

export interface AddedSource {
  source: Source;
  job: Job;
}

export async function listSources(projectId: string, params: ListSourcesParams = {}) {
  return (await api.get<{ data: Source[] }>(`/projects/${projectId}/sources`, { params })).data
    .data;
}

/** One PDF per request (spec 5.3: uploads go one at a time, with progress). */
export async function uploadPdf(
  projectId: string,
  file: File,
  onProgress?: (percent: number) => void,
): Promise<AddedSource> {
  const form = new FormData();
  form.append('type', 'pdf');
  form.append('file', file);
  const { data } = await api.post<{ data: AddedSource }>(`/projects/${projectId}/sources`, form, {
    onUploadProgress: (event: AxiosProgressEvent) => {
      if (onProgress && event.total) onProgress(Math.round((event.loaded / event.total) * 100));
    },
  });
  return data.data;
}

export type AddLinkBody = components['schemas']['AddLinkSource'];
export type AddTextBody = components['schemas']['AddTextSource'];

/** A web link, DOI or arXiv link (F23). Python fetches it; it may end `unreadable`. */
export async function addLink(projectId: string, url: string): Promise<AddedSource> {
  const body: AddLinkBody = { type: 'url', url };
  return (await api.post<{ data: AddedSource }>(`/projects/${projectId}/sources`, body)).data.data;
}

/** Pasted text with optional citation details (F23). */
export async function addText(
  projectId: string,
  body: Omit<AddTextBody, 'type'>,
): Promise<AddedSource> {
  const payload: AddTextBody = { type: 'text', ...body };
  return (await api.post<{ data: AddedSource }>(`/projects/${projectId}/sources`, payload)).data
    .data;
}

export async function updateSource(projectId: string, sourceId: string, body: SourceMetadataInput) {
  return (await api.patch<{ data: Source }>(`/projects/${projectId}/sources/${sourceId}`, body))
    .data.data;
}

export async function deleteSource(projectId: string, sourceId: string): Promise<void> {
  await api.delete(`/projects/${projectId}/sources/${sourceId}`);
}

export async function retrySource(projectId: string, sourceId: string): Promise<AddedSource> {
  return (await api.post<{ data: AddedSource }>(`/projects/${projectId}/sources/${sourceId}/retry`))
    .data.data;
}

export async function listSourceFiles(projectId: string, sourceId: string) {
  return (await api.get<{ data: SourceFile[] }>(`/projects/${projectId}/sources/${sourceId}/files`))
    .data.data;
}

export async function getJob(jobId: string): Promise<Job> {
  return (await api.get<{ data: Job }>(`/jobs/${jobId}`)).data.data;
}

export async function warmUpAi(): Promise<boolean> {
  return (await api.get<{ data: { ready: boolean } }>('/ai/warmup')).data.data.ready;
}
