import { api } from '@/lib/api/client';
import type { components } from '@/lib/api/schema';
import type { Project } from '@/features/projects/api';
import type { Synthesis } from '@/features/research/api';

/** Sharing endpoint calls (spec F18, contract tag "Sharing"). Types come from openapi.yaml. */

export type ProjectMember = components['schemas']['ProjectMember'];
export type ProjectMembers = components['schemas']['ProjectMembers'];
export type MemberInvite = components['schemas']['MemberInvite'];
export type MemberInvited = components['schemas']['MemberInvited'];
export type MemberRole = MemberInvite['role'];

export async function listMembers(projectId: string): Promise<ProjectMembers> {
  return (await api.get<{ data: ProjectMembers }>(`/projects/${projectId}/members`)).data.data;
}

export async function inviteMember(projectId: string, body: MemberInvite): Promise<MemberInvited> {
  return (await api.post<{ data: MemberInvited }>(`/projects/${projectId}/members`, body)).data
    .data;
}

export async function removeMember(projectId: string, memberId: string): Promise<void> {
  await api.delete(`/projects/${projectId}/members/${memberId}`);
}

export async function acceptInvite(token: string): Promise<Project> {
  return (await api.post<{ data: Project }>('/invites/accept', { token })).data.data;
}

/** Publishing a synthesis as a public page (F19); both return the updated synthesis. */
export async function publishSynthesis(projectId: string, synthesisId: string): Promise<Synthesis> {
  return (
    await api.post<{ data: Synthesis }>(`/projects/${projectId}/syntheses/${synthesisId}/publish`)
  ).data.data;
}

export async function unpublishSynthesis(
  projectId: string,
  synthesisId: string,
): Promise<Synthesis> {
  return (
    await api.delete<{ data: Synthesis }>(`/projects/${projectId}/syntheses/${synthesisId}/publish`)
  ).data.data;
}
