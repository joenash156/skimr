import { ExternalLink, Globe } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Card } from '@/components/ui/Card';
import { ConfirmDialog } from '@/components/ui/ConfirmDialog';
import { Select } from '@/components/ui/Select';
import { Skeleton } from '@/components/ui/Skeleton';
import { Switch } from '@/components/ui/Switch';
import { useSyntheses, useSynthesis } from '@/features/research/queries';
import { errorMessage } from '@/lib/api/errors';
import { formatDate } from '@/lib/format';
import { CopyLink } from './CopyLink';
import { usePublishSynthesis } from './queries';

/**
 * The public page of a synthesis (spec 5.3, F19). Opt-in, owner only, one
 * version at a time; the link stays the same when another version is published.
 */
export function PublishCard({ projectId }: { projectId: string }) {
  const { t, i18n } = useTranslation(['sharing', 'common']);
  const syntheses = useSyntheses(projectId);
  const versions = syntheses.data?.versions ?? [];
  const published = versions.find((version) => version.is_public);
  const page = useSynthesis(projectId, published?.id);
  const mutation = usePublishSynthesis(projectId);
  const [chosen, setChosen] = useState<string | undefined>();
  const [confirm, setConfirm] = useState<'publish' | 'unpublish' | null>(null);
  const [error, setError] = useState<string | null>(null);

  const selectedId = chosen ?? published?.id ?? versions[0]?.id;
  const selected = versions.find((version) => version.id === selectedId) ?? versions[0];
  const publicUrl = published ? page.data?.public_url : null;

  const run = async (publish: boolean, synthesisId: string) => {
    setError(null);
    try {
      await mutation.mutateAsync({ synthesisId, publish });
      setConfirm(null);
    } catch (failure) {
      setConfirm(null);
      setError(errorMessage(failure, t));
    }
  };

  return (
    <Card className="flex flex-col gap-4">
      <div className="flex items-start gap-3">
        <Globe aria-hidden="true" className="mt-0.5 size-5 shrink-0 text-primary" />
        <div>
          <h3 className="font-medium">{t('publish.title')}</h3>
          <p className="text-sm text-muted">{t('publish.description')}</p>
        </div>
      </div>

      {syntheses.isPending ? (
        <Skeleton className="h-12 w-full" />
      ) : syntheses.isError ? (
        <Alert tone="danger">{errorMessage(syntheses.error, t)}</Alert>
      ) : !selected ? (
        <p className="text-sm text-muted">
          {t('publish.none')}{' '}
          <Link
            to={`/projects/${projectId}/synthesis`}
            className="font-medium text-primary underline"
          >
            {t('publish.open_synthesis')}
          </Link>
        </p>
      ) : (
        <>
          {error && <Alert tone="danger">{error}</Alert>}
          <Switch
            label={t('publish.switch')}
            description={
              published ? t('publish.on', { version: published.version }) : t('publish.off')
            }
            checked={Boolean(published)}
            disabled={mutation.isPending}
            onCheckedChange={(next) => setConfirm(next ? 'publish' : 'unpublish')}
          />
          {versions.length > 1 && (
            <div className="flex flex-wrap items-end gap-2">
              <Select
                label={t('publish.version')}
                value={selected.id}
                onChange={(event) => setChosen(event.target.value)}
                options={versions.map((version) => ({
                  value: version.id,
                  label: t('publish.version_option', {
                    version: version.version,
                    date: formatDate(version.created_at, i18n.language),
                  }),
                }))}
                className="min-w-0 flex-1"
              />
              {published && selected.id !== published.id && (
                <Button
                  variant="secondary"
                  loading={mutation.isPending}
                  onClick={() => void run(true, selected.id)}
                >
                  {t('publish.switch_version', { version: selected.version })}
                </Button>
              )}
            </div>
          )}
          {published &&
            (publicUrl ? (
              <div className="flex flex-col gap-2">
                <CopyLink label={t('publish.link')} link={publicUrl} />
                <a
                  href={publicUrl}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="inline-flex items-center gap-1 self-start text-sm font-medium text-primary hover:underline"
                >
                  <ExternalLink aria-hidden="true" className="size-4" />
                  {t('publish.open')}
                  <span className="sr-only"> {t('publish.new_tab')}</span>
                </a>
              </div>
            ) : (
              <Skeleton className="h-10 w-full" />
            ))}
        </>
      )}

      <ConfirmDialog
        open={confirm === 'publish'}
        onOpenChange={(open) => !open && setConfirm(null)}
        title={t('publish.confirm_title', { version: selected?.version ?? 1 })}
        description={
          <span className="flex flex-col gap-2">
            <span>{t('publish.warning_public')}</span>
            <span>{t('publish.warning_contents')}</span>
            <span>{t('publish.warning_private')}</span>
          </span>
        }
        confirmLabel={t('publish.confirm_action')}
        onConfirm={() => (selected ? run(true, selected.id) : undefined)}
      />
      <ConfirmDialog
        open={confirm === 'unpublish'}
        onOpenChange={(open) => !open && setConfirm(null)}
        tone="danger"
        title={t('publish.unpublish_title')}
        description={t('publish.unpublish_body')}
        confirmLabel={t('publish.unpublish_action')}
        onConfirm={() => (published ? run(false, published.id) : undefined)}
      />
    </Card>
  );
}
