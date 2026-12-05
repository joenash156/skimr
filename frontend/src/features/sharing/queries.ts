import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { projectKeys } from '@/features/projects/queries';
import type { Synthesis } from '@/features/research/api';
import { researchKeys } from '@/features/research/queries';
import {
  acceptInvite,
  inviteMember,
  listMembers,
  publishSynthesis,
  removeMember,
  unpublishSynthesis,
  type MemberInvite,
} from './api';

export const memberKeys = {
  list: (projectId: string) => ['projects', 'members', projectId] as const,
};

export function useMembers(projectId: string, enabled = true) {
  return useQuery({
    queryKey: memberKeys.list(projectId),
    queryFn: () => listMembers(projectId),
    enabled,
  });
}

export function useInviteMember(projectId: string) {
  const client = useQueryClient();
  return useMutation({
    mutationFn: (body: MemberInvite) => inviteMember(projectId, body),
    onSuccess: () => void client.invalidateQueries({ queryKey: memberKeys.list(projectId) }),
  });
}

export function useRemoveMember(projectId: string) {
  const client = useQueryClient();
  return useMutation({
    mutationFn: (memberId: string) => removeMember(projectId, memberId),
    onSuccess: () => void client.invalidateQueries({ queryKey: memberKeys.list(projectId) }),
  });
}

export function useAcceptInvite() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: (token: string) => acceptInvite(token),
    onSuccess: (project) => {
      client.setQueryData(projectKeys.detail(project.id), project);
      void client.invalidateQueries({ queryKey: projectKeys.lists() });
    },
  });
}

/** Publish or unpublish one synthesis version (F19). */
export function usePublishSynthesis(projectId: string) {
  const client = useQueryClient();
  return useMutation({
    mutationFn: ({ synthesisId, publish }: { synthesisId: string; publish: boolean }) =>
      publish
        ? publishSynthesis(projectId, synthesisId)
        : unpublishSynthesis(projectId, synthesisId),
    onSuccess: (synthesis: Synthesis) => {
      client.setQueryData(researchKeys.synthesis(projectId, synthesis.id), synthesis);
      // Publishing one version takes the others down, so refresh every version.
      void client.invalidateQueries({ queryKey: researchKeys.syntheses(projectId) });
    },
  });
}
