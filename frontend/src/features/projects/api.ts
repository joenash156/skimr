import { api } from '@/lib/api/client';
import type { components, paths } from '@/lib/api/schema';

/** Project endpoint calls (spec 10.2, contract tag "Projects"). Types come from openapi.yaml. */

export type Project = components['schemas']['Project'];
export type ProjectInput = components['schemas']['ProjectInput'];
export type ProjectUpdate = components['schemas']['ProjectUpdate'];
export type ProjectStatus = Project['status'];
export type Pagination = components['schemas']['Pagination'];
export type ListProjectsParams = NonNullable<paths['/projects']['get']['parameters']['query']>;

export interface ProjectPage {
  items: Project[];
  meta: Pagination;
}

export async function listProjects(params: ListProjectsParams): Promise<ProjectPage> {
  const { data } = await api.get<{ data: Project[]; meta: Pagination }>('/projects', { params });
  return { items: data.data, meta: data.meta };
}

export async function getProject(id: string): Promise<Project> {
  return (await api.get<{ data: Project }>(`/projects/${id}`)).data.data;
}

export async function createProject(body: ProjectInput): Promise<Project> {
  return (await api.post<{ data: Project }>('/projects', body)).data.data;
}

export async function updateProject(id: string, body: ProjectUpdate): Promise<Project> {
  return (await api.patch<{ data: Project }>(`/projects/${id}`, body)).data.data;
}

export async function deleteProject(id: string): Promise<void> {
  await api.delete(`/projects/${id}`);
}
