import { CheckCircle2, Clock, Loader2, TriangleAlert } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/Badge';
import { ProgressBar } from '@/components/ui/ProgressBar';
import type { Job, Source } from './api';

/** Error codes with their own explanation in sources.json (`errors.*`). */
const KNOWN_ERRORS = new Set([
  'invalid_pdf',
  'encrypted_pdf',
  'file_too_large',
  'ocr_unreadable',
  'timed_out',
  'lost',
  'provider_unavailable',
  // Links (F23) and pasted text.
  'login_required',
  'js_required',
  'blocked',
  'too_short',
  'unsafe_url',
  'fetch_failed',
  'empty_text',
  'text_too_long',
]);

export function sourceErrorText(source: Source, t: (key: string) => string): string {
  if (source.error_message) return source.error_message;
  return t(
    source.error_code && KNOWN_ERRORS.has(source.error_code)
      ? `errors.${source.error_code}`
      : 'errors.default',
  );
}

/**
 * A source's processing state (spec 5.3): live progress while its job runs,
 * then ready, or what went wrong in plain words.
 */
export function SourceStatusCell({ source, job }: { source: Source; job: Job | null | undefined }) {
  const { t } = useTranslation('sources');

  if (job && (job.status === 'queued' || job.status === 'running')) {
    if (job.status === 'queued') {
      return (
        <span className="inline-flex items-center gap-1.5 text-xs text-muted">
          <Clock aria-hidden="true" className="size-3.5" />
          {t('status.queued')}
        </span>
      );
    }
    return (
      <div className="flex w-full max-w-48 flex-col gap-1">
        <span className="inline-flex items-center gap-1.5 text-xs text-muted">
          <Loader2
            aria-hidden="true"
            className="size-3.5 animate-spin motion-reduce:animate-none"
          />
          {t('status.progress', { percent: job.progress })}
        </span>
        <ProgressBar value={job.progress} label={t('status.processing')} />
      </div>
    );
  }

  switch (source.status) {
    case 'ready':
      return (
        <Badge tone="success">
          <CheckCircle2 aria-hidden="true" className="size-3.5" />
          {t('status.ready')}
        </Badge>
      );
    case 'abstract_only':
      return <Badge tone="warning">{t('status.abstract_only')}</Badge>;
    case 'failed':
    case 'unreadable':
      return (
        <div className="flex flex-col items-start gap-1">
          <Badge tone={source.status === 'failed' ? 'danger' : 'warning'}>
            <TriangleAlert aria-hidden="true" className="size-3.5" />
            {t(`status.${source.status}`)}
          </Badge>
          <p className="max-w-xs text-xs text-muted">{sourceErrorText(source, t)}</p>
        </div>
      );
    default:
      return <Badge>{t(`status.${source.status}`)}</Badge>;
  }
}
