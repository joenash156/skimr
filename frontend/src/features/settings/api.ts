import { api } from '@/lib/api/client';
import type { Me } from '@/lib/auth/me';
import { fileNameFrom } from '@/features/export/api';

/** POST /me/avatar: the server re-encodes the photo and returns the updated user. */
export async function uploadAvatar(file: File): Promise<Me> {
  const form = new FormData();
  form.append('file', file);
  return (await api.post<{ data: Me }>('/me/avatar', form)).data.data;
}

export async function deleteAvatar(): Promise<Me> {
  return (await api.delete<{ data: Me }>('/me/avatar')).data.data;
}

/** POST /me/password: ends every session, this one included. */
export async function changePassword(body: {
  current_password: string;
  password: string;
  password_confirmation: string;
}): Promise<void> {
  await api.post('/me/password', body);
}

/** POST /me/email: sends a confirmation link to the new address. Returns the message to show. */
export async function changeEmail(body: { email: string; password: string }): Promise<string> {
  return (await api.post<{ data: { message: string } }>('/me/email', body)).data.data.message;
}

/** DELETE /me: 30-day soft delete; ends every session. */
export async function deleteAccount(password: string): Promise<void> {
  await api.delete('/me', { data: { password } });
}

/** GET /me/export, saved through the browser. */
export async function downloadMyData(): Promise<string> {
  const response = await api.get<Blob>('/me/export', { responseType: 'blob' });
  const name = fileNameFrom(response.headers['content-disposition'], 'skimr-data.json');
  const url = URL.createObjectURL(response.data);
  const link = document.createElement('a');
  link.href = url;
  link.download = name;
  document.body.append(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(url), 10_000);
  return name;
}
