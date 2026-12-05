import { BookMarked, FileText, Loader2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Card } from '@/components/ui/Card';
import { Select } from '@/components/ui/Select';
import { Skeleton } from '@/components/ui/Skeleton';
import { useWorkspace } from '@/features/projects/workspace/ProjectWorkspace';
import { useSyntheses } from '@/features/research/queries';
import { errorMessage } from '@/lib/api/errors';
import { formatDate } from '@/lib/format';
import { downloadExport, type CitationStyle, type ExportFormat } from './api';

const STYLES: readonly CitationStyle[] = ['apa7', 'mla9', 'harvard'];

/** Export (spec 5.3, F17): the synthesis as Word, the references as BibTeX or RIS. */
export function ExportTab() {
  const { t, i18n } = useTranslation(['export', 'common']);
  const { project } = useWorkspace();
  const syntheses = useSyntheses(project.id);
  const [style, setStyle] = useState<CitationStyle>('apa7');
  const [busy, setBusy] = useState<ExportFormat | null>(null);
  const [message, setMessage] = useState<{ tone: 'success' | 'danger'; text: string } | null>(null);
  const latest = syntheses.data?.versions[0];
  const hasSources = project.ready_count > 0;

  const download = async (format: ExportFormat) => {
    setBusy(format);
    setMessage(null);
    try {
      const name = await downloadExport(project.id, format, style);
      setMessage({ tone: 'success', text: t('downloaded', { name }) });
    } catch (error) {
      setMessage({ tone: 'danger', text: errorMessage(error, t) });
    } finally {
      setBusy(null);
    }
  };

  const button = (format: ExportFormat, label: string, disabled: boolean) => (
    <Button
      variant={format === 'docx' ? 'primary' : 'secondary'}
      onClick={() => void download(format)}
      disabled={disabled || busy !== null}
    >
      {busy === format && <Loader2 aria-hidden="true" className="size-4 animate-spin" />}
      {label}
    </Button>
  );

  return (
    <section aria-labelledby="export-heading" className="flex flex-col gap-4">
      <div>
        <h2 id="export-heading" className="text-lg font-semibold">
          {t('title')}
        </h2>
        <p className="text-sm text-muted">{t('description')}</p>
      </div>

      {message && <Alert tone={message.tone}>{message.text}</Alert>}

      <div className="grid gap-4 lg:grid-cols-2">
        <Card className="flex flex-col gap-4">
          <div className="flex items-start gap-3">
            <FileText aria-hidden="true" className="mt-0.5 size-5 shrink-0 text-primary" />
            <div>
              <h3 className="font-medium">{t('word.title')}</h3>
              <p className="text-sm text-muted">{t('word.description')}</p>
            </div>
          </div>
          <Select
            label={t('style.label')}
            value={style}
            onChange={(event) => setStyle(event.target.value as CitationStyle)}
            options={STYLES.map((value) => ({ value, label: t(`style.${value}`) }))}
          />
          {syntheses.isPending ? (
            <Skeleton className="h-5 w-48" />
          ) : latest ? (
            <p className="text-sm text-muted">
              {t('word.latest', {
                version: latest.version,
                date: formatDate(latest.created_at, i18n.language),
              })}
            </p>
          ) : (
            <p className="text-sm text-muted">
              {t('word.none')}{' '}
              <Link
                to={`/projects/${project.id}/synthesis`}
                className="font-medium text-fg underline"
              >
                {t('word.go_synthesis')}
              </Link>
            </p>
          )}
          <div>{button('docx', t('word.download'), !latest)}</div>
        </Card>

        <Card className="flex flex-col gap-4">
          <div className="flex items-start gap-3">
            <BookMarked aria-hidden="true" className="mt-0.5 size-5 shrink-0 text-primary" />
            <div>
              <h3 className="font-medium">{t('references.title')}</h3>
              <p className="text-sm text-muted">{t('references.description')}</p>
            </div>
          </div>
          {!hasSources && <p className="text-sm text-muted">{t('references.none')}</p>}
          <div className="mt-auto flex flex-wrap gap-2">
            {button('bibtex', t('references.bibtex'), !hasSources)}
            {button('ris', t('references.ris'), !hasSources)}
          </div>
        </Card>
      </div>
    </section>
  );
}
