import { useEffect } from 'react';
import { useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { z } from 'zod';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { Input } from '@/components/ui/Input';
import { Select } from '@/components/ui/Select';
import { Textarea } from '@/components/ui/Textarea';
import { applyServerFieldErrors } from '@/lib/forms/serverErrors';
import { useFieldError } from '@/lib/forms/useFieldError';
import { optionalText, requiredText } from '@/lib/forms/validation';
import { zodResolver } from '@/lib/forms/zodResolver';
import { toast, toastError } from '@/lib/toast';
import type { Author, Source, WorkType } from './api';
import { useUpdateSource } from './queries';

const WORK_TYPES: readonly WorkType[] = [
  'journal_article',
  'book',
  'chapter',
  'report',
  'web_page',
  'thesis',
  'other',
];

const schema = z.object({
  title: requiredText(500),
  authors: optionalText(6000),
  year: z
    .string()
    .trim()
    .refine(
      (value) =>
        value === '' || (/^\d{4}$/.test(value) && Number(value) >= 1000 && Number(value) <= 2100),
      'sources:edit.year_invalid',
    ),
  venue: optionalText(300),
  publisher: optionalText(300),
  page_range: optionalText(100),
  doi: optionalText(255),
  work_type: z.enum(WORK_TYPES as [WorkType, ...WorkType[]]),
});
type Values = z.input<typeof schema>;

const FIELDS = [
  'title',
  'authors',
  'year',
  'venue',
  'publisher',
  'page_range',
  'doi',
  'work_type',
] as const;

/** "Family, Given" per line, the way citation managers list names. */
export function authorsToText(authors: readonly Author[]): string {
  return authors
    .map((author) => [author.family, author.given].filter(Boolean).join(', '))
    .join('\n');
}

export function textToAuthors(text: string): Author[] {
  return text
    .split('\n')
    .map((line) => line.trim())
    .filter(Boolean)
    .slice(0, 50)
    .map((line) => {
      const [family = '', ...given] = line.split(',');
      return { family: family.trim(), given: given.join(',').trim() };
    });
}

export interface EditSourceDialogProps {
  projectId: string;
  source: Source;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}

/** Correct a source's citation details (spec 5.3: "edit metadata"). */
export function EditSourceDialog({ projectId, source, open, onOpenChange }: EditSourceDialogProps) {
  const { t } = useTranslation(['sources', 'common']);
  const update = useUpdateSource(projectId, source.id);

  const defaults = (): Values => ({
    title: source.title ?? '',
    authors: authorsToText(source.authors),
    year: source.year ? String(source.year) : '',
    venue: source.venue ?? '',
    publisher: source.publisher ?? '',
    page_range: source.page_range ?? '',
    doi: source.doi ?? '',
    work_type: source.work_type,
  });
  const { register, handleSubmit, reset, setError, formState } = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: defaults(),
    mode: 'onTouched',
  });
  const fieldError = useFieldError(formState);

  useEffect(() => {
    if (open) reset(defaults());
    // eslint-disable-next-line react-hooks/exhaustive-deps -- only when opening
  }, [open, source.id]);

  const onSubmit = handleSubmit((values) =>
    update.mutate(
      {
        title: values.title,
        authors: textToAuthors(values.authors ?? ''),
        year: values.year ? Number(values.year) : null,
        venue: values.venue || null,
        publisher: values.publisher || null,
        page_range: values.page_range || null,
        doi: values.doi || null,
        work_type: values.work_type,
      },
      {
        onSuccess: () => {
          toast({ tone: 'success', title: t('edit.saved') });
          onOpenChange(false);
        },
        onError: (error) => {
          if (!applyServerFieldErrors(error, setError, FIELDS)) toastError(error, t);
        },
      },
    ),
  );

  const formId = `edit-source-${source.id}`;
  return (
    <Dialog
      open={open}
      onOpenChange={onOpenChange}
      dismissible={!update.isPending}
      size="lg"
      title={t('edit.title')}
      description={t('edit.description')}
      footer={
        <>
          <Button
            variant="secondary"
            onClick={() => onOpenChange(false)}
            disabled={update.isPending}
          >
            {t('common:ui.cancel')}
          </Button>
          <Button type="submit" form={formId} loading={update.isPending}>
            {t('edit.save')}
          </Button>
        </>
      }
    >
      <form id={formId} onSubmit={onSubmit} noValidate className="grid gap-4 sm:grid-cols-6">
        <Input
          label={t('edit.source_title')}
          required
          className="sm:col-span-6"
          error={fieldError(formState.errors.title)}
          {...register('title')}
        />
        <Textarea
          label={t('edit.authors')}
          hint={t('edit.authors_hint')}
          rows={3}
          className="sm:col-span-6"
          error={fieldError(formState.errors.authors)}
          {...register('authors')}
        />
        <Input
          label={t('edit.year')}
          inputMode="numeric"
          className="sm:col-span-2"
          error={fieldError(formState.errors.year)}
          {...register('year')}
        />
        <Select
          label={t('edit.work_type')}
          className="sm:col-span-4"
          options={WORK_TYPES.map((type) => ({ value: type, label: t(`type.${type}`) }))}
          {...register('work_type')}
        />
        <Input
          label={t('edit.venue')}
          className="sm:col-span-6"
          error={fieldError(formState.errors.venue)}
          {...register('venue')}
        />
        <Input
          label={t('edit.publisher')}
          className="sm:col-span-3"
          error={fieldError(formState.errors.publisher)}
          {...register('publisher')}
        />
        <Input
          label={t('edit.pages')}
          className="sm:col-span-3"
          error={fieldError(formState.errors.page_range)}
          {...register('page_range')}
        />
        <Input
          label={t('edit.doi')}
          className="sm:col-span-6"
          placeholder="10.1234/abcd.5678"
          error={fieldError(formState.errors.doi)}
          {...register('doi')}
        />
      </form>
    </Dialog>
  );
}
