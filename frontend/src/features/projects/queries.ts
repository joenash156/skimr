import {
  keepPreviousData,
  useMutation,
  useQuery,
  useQueryClient,
  type QueryClient,
} from '@tanstack/react-query';
import {
  createProject,
  deleteProject,
  getProject,
  listProjects,
  updateProject,
  type ListProjectsParams,
  type Project,
  type ProjectInput,
  type ProjectUpdate,
} from './api';

export const projectKeys = {
  all: ['projects'] as const,
  lists: () => [...projectKeys.all, 'list'] as const,
  list: (params: ListProjectsParams) => [...projectKeys.lists(), params] as const,
  detail: (id: string) => [...projectKeys.all, 'detail', id] as const,
};

export function useProjects(params: ListProjectsParams) {
  return useQuery({
    queryKey: projectKeys.list(params),
    queryFn: () => listProjects(params),
    // Keep the old page on screen while the next one loads (no flicker when searching).
    placeholderData: keepPreviousData,
  });
}

export function useProject(id: string) {
  return useQuery({ queryKey: projectKeys.detail(id), queryFn: () => getProject(id) });
}

/** After any change, refresh the lists and put the new copy in the detail cache. */
function remember(client: QueryClient, project: Project) {
  client.setQueryData(projectKeys.detail(project.id), project);
  void client.invalidateQueries({ queryKey: projectKeys.lists() });
}

export function useCreateProject() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: (body: ProjectInput) => createProject(body),
    onSuccess: (project) => remember(client, project),
  });
}

export function useUpdateProject(id: string) {
  const client = useQueryClient();
  return useMutation({
    mutationFn: (body: ProjectUpdate) => updateProject(id, body),
    onSuccess: (project) => remember(client, project),
  });
}

export function useDeleteProject() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: (id: string) => deleteProject(id),
    onSuccess: (_, id) => {
      client.removeQueries({ queryKey: projectKeys.detail(id) });
      void client.invalidateQueries({ queryKey: projectKeys.lists() });
    },
  });
}
