import { useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { Input } from '@/components/ui/Input';
import { Textarea } from '@/components/ui/Textarea';
import { normalizeError } from '@/lib/api/errors';
import { toast } from '@/lib/toast';
import { addText } from './api';
import { textToAuthors } from './EditSourceDialog';
import { useRefreshSources } from './queries';

export const MAX_TEXT = 50_000;

export interface PasteTextDialogProps {
  projectId: string;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** Pre-filled from an unreadable link ("Paste text" fallback). */
  initial?: { title?: string | null; url?: string | null } | undefined;
}

type Field = 'title' | 'text' | 'authors' | 'year' | 'publisher' | 'url';

/**
 * Paste text (spec 5.3, F23): notes, or a page Skimr couldn't read. Labelled
 * "Pasted text" everywhere so it is never mistaken for a journal article.
 */
export function PasteTextDialog({ projectId, open, onOpenChange, initial }: PasteTextDialogProps) {
  const { t, i18n } = useTranslation(['sources', 'common']);
  const empty = { title: '', text: '', authors: '', year: '', publisher: '', url: '' };
  const [values, setValues] = useState<Record<Field, string>>(empty);
  const [errors, setErrors] = useState<Partial<Record<Field, string>>>({});
  const [pending, setPending] = useState(false);
  const [wasOpen, setWasOpen] = useState(open);
  const refresh = useRefreshSources(projectId);

  // Fresh form each time it opens, pre-filled from the unreadable link if any.
  if (open !== wasOpen) {
    setWasOpen(open);
    if (open) {
      setValues({ ...empty, title: initial?.title ?? '', url: initial?.url ?? '' });
      setErrors({});
    }
  }

  const set = (field: Field) => (event: { target: { value: string } }) => {
    setValues((current) => ({ ...current, [field]: event.target.value }));
    setErrors((current) => ({ ...current, [field]: undefined }));
  };

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    const found: Partial<Record<Field, string>> = {};
    if (values.title.trim() === '') found.title = t('common:validation.required');
    if (values.text.trim() === '') found.text = t('common:validation.required');
    if (values.text.length > MAX_TEXT) found.text = t('common:validation.too_long');
    if (values.year.trim() !== '' && !/^\d{4}$/.test(values.year.trim()))
      found.year = t('edit.year_invalid');
    if (Object.keys(found).length > 0) {
      setErrors(found);
      return;
    }
    setPending(true);
    try {
      await addText(projectId, {
        title: values.title.trim(),
        text: values.text,
        authors: textToAuthors(values.authors),
        year: values.year.trim() ? Number(values.year) : null,
        publisher: values.publisher.trim() || null,
        url: values.url.trim() || null,
      });
      refresh();
      toast({ tone: 'success', title: t('paste.added') });
      setPending(false);
      onOpenChange(false);
    } catch (caught) {
      const apiError = normalizeError(caught);
      const fromApi: Partial<Record<Field, string>> = {};
      for (const field of ['title', 'text', 'authors', 'year', 'publisher', 'url'] as const) {
        if (apiError.fields[field]) fromApi[field] = apiError.fields[field];
      }
      setErrors(
        Object.keys(fromApi).length > 0
          ? fromApi
          : { text: apiError.message || t('common:errors.unknown') },
      );
      setPending(false);
    }
  };

  const count = new Intl.NumberFormat(i18n.language).format(values.text.length);
  const limit = new Intl.NumberFormat(i18n.language).format(MAX_TEXT);

  return (
    <Dialog
      open={open}
      onOpenChange={(next) => !pending && onOpenChange(next)}
      dismissible={!pending}
      size="lg"
      title={t('paste.title')}
      description={t('paste.description')}
      footer={
        <>
          <Button variant="secondary" onClick={() => onOpenChange(false)} disabled={pending}>
            {t('common:ui.cancel')}
          </Button>
          <Button type="submit" form="paste-text-form" loading={pending}>
            {t('paste.submit')}
          </Button>
        </>
      }
    >
      <form
        id="paste-text-form"
        onSubmit={(event) => void submit(event)}
        noValidate
        className="grid gap-4 sm:grid-cols-6"
      >
        <Input
          label={t('paste.source_title')}
          required
          className="sm:col-span-6"
          value={values.title}
          onChange={set('title')}
          error={errors.title}
          maxLength={500}
        />
        <div className="flex flex-col gap-1 sm:col-span-6">
          <Textarea
            label={t('paste.text')}
            required
            rows={9}
            value={values.text}
            onChange={set('text')}
            error={errors.text}
            maxLength={MAX_TEXT}
          />
          <p
            className={
              values.text.length > MAX_TEXT * 0.95
                ? 'text-end text-xs text-warning'
                : 'text-end text-xs text-muted'
            }
            aria-live="polite"
          >
            {t('paste.counter', { count, limit })}
          </p>
        </div>
        <Textarea
          label={t('edit.authors')}
          hint={t('edit.authors_hint')}
          rows={2}
          className="sm:col-span-6"
          value={values.authors}
          onChange={set('authors')}
          error={errors.authors}
        />
        <Input
          label={t('edit.year')}
          inputMode="numeric"
          className="sm:col-span-2"
          value={values.year}
          onChange={set('year')}
          error={errors.year}
        />
        <Input
          label={t('edit.publisher')}
          className="sm:col-span-4"
          value={values.publisher}
          onChange={set('publisher')}
          error={errors.publisher}
        />
        <Input
          label={t('paste.url')}
          inputMode="url"
          className="sm:col-span-6"
          value={values.url}
          onChange={set('url')}
          error={errors.url}
        />
      </form>
    </Dialog>
  );
}
