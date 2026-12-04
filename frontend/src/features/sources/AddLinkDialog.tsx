import { useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { Input } from '@/components/ui/Input';
import { normalizeError } from '@/lib/api/errors';
import { toast } from '@/lib/toast';
import { addLink } from './api';
import { useRefreshSources } from './queries';

/** A DOI, arXiv id or web address the user can paste as is. */
export function normalizeLink(value: string): string | null {
  const text = value.trim();
  if (text === '' || text.length > 2048) return null;
  if (/^(doi:)?10\.\d{4,9}\/\S+$/i.test(text))
    return `https://doi.org/${text.replace(/^doi:/i, '')}`;
  const withScheme = /^https?:\/\//i.test(text) ? text : `https://${text}`;
  try {
    const url = new URL(withScheme);
    return url.hostname.includes('.') ? url.toString() : null;
  } catch {
    return null;
  }
}

export interface AddLinkDialogProps {
  projectId: string;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}

/**
 * Add a link (spec 5.3, F23): web pages, reports, DOI and arXiv links, direct
 * PDF links. Python reads it in the background; a page it can't read ends
 * "unreadable" with upload and paste fallbacks in the sources list.
 */
export function AddLinkDialog({ projectId, open, onOpenChange }: AddLinkDialogProps) {
  const { t } = useTranslation(['sources', 'common']);
  const [value, setValue] = useState('');
  const [error, setError] = useState<string | undefined>();
  const [pending, setPending] = useState(false);
  const refresh = useRefreshSources(projectId);

  const close = (next: boolean) => {
    if (pending) return;
    if (!next) {
      setValue('');
      setError(undefined);
    }
    onOpenChange(next);
  };

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    const url = normalizeLink(value);
    if (!url) {
      setError(t('link.invalid'));
      return;
    }
    setPending(true);
    try {
      await addLink(projectId, url);
      refresh();
      toast({ tone: 'success', title: t('link.added') });
      setPending(false);
      close(false);
    } catch (caught) {
      const apiError = normalizeError(caught);
      setError(apiError.fields.url ?? (apiError.message || t('common:errors.unknown')));
      setPending(false);
    }
  };

  return (
    <Dialog
      open={open}
      onOpenChange={close}
      dismissible={!pending}
      title={t('link.title')}
      description={t('link.description')}
      footer={
        <>
          <Button variant="secondary" onClick={() => close(false)} disabled={pending}>
            {t('common:ui.cancel')}
          </Button>
          <Button
            type="submit"
            form="add-link-form"
            loading={pending}
            disabled={value.trim() === ''}
          >
            {t('link.submit')}
          </Button>
        </>
      }
    >
      <form
        id="add-link-form"
        onSubmit={(event) => void submit(event)}
        noValidate
        className="flex flex-col gap-3"
      >
        <Input
          label={t('link.label')}
          placeholder="https://doi.org/10.1234/abcd.5678"
          inputMode="url"
          autoComplete="off"
          value={value}
          error={error}
          onChange={(event) => {
            setValue(event.target.value);
            setError(undefined);
          }}
          hint={t('link.hint')}
        />
        <p className="text-xs text-muted">{t('link.limits')}</p>
      </form>
    </Dialog>
  );
}
