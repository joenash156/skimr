import { api } from '@/lib/api/client';

export type ExportFormat = 'docx' | 'bibtex' | 'ris';
export type CitationStyle = 'apa7' | 'mla9' | 'harvard';

/** Reads the file name from `Content-Disposition`, or falls back to a sensible one. */
export function fileNameFrom(header: unknown, fallback: string): string {
  if (typeof header !== 'string') return fallback;
  const utf8 = /filename\*=UTF-8''([^;]+)/i.exec(header);
  if (utf8?.[1]) return decodeURIComponent(utf8[1]);
  const plain = /filename="([^"]+)"/i.exec(header);
  return plain?.[1] ?? fallback;
}

/**
 * Downloads an export (F17) and saves it through the browser. The API client
 * turns JSON error bodies that arrive as a Blob back into its usual errors.
 */
export async function downloadExport(
  projectId: string,
  format: ExportFormat,
  style: CitationStyle,
): Promise<string> {
  const response = await api.get<Blob>(`/projects/${projectId}/export`, {
    params: { format, style },
    responseType: 'blob',
  });
  const extension = format === 'docx' ? 'docx' : format === 'bibtex' ? 'bib' : 'ris';
  const name = fileNameFrom(response.headers['content-disposition'], `skimr-export.${extension}`);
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
