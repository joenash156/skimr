import { useEffect } from 'react';
import { useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { z } from 'zod';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { Input } from '@/components/ui/Input';
import { Select } from '@/components/ui/Select';
import { Textarea } from '@/components/ui/Textarea';
import { useAuth } from '@/lib/auth/useAuth';
import { applyServerFieldErrors } from '@/lib/forms/serverErrors';
import { useFieldError } from '@/lib/forms/useFieldError';
import { optionalText, requiredText } from '@/lib/forms/validation';
import { zodResolver } from '@/lib/forms/zodResolver';
import { isSupportedLanguage, SUPPORTED_LANGUAGES } from '@/lib/i18n';
import { toast, toastError } from '@/lib/toast';
import type { Project } from './api';
import { useCreateProject, useUpdateProject } from './queries';

const schema = z.object({
  title: requiredText(200),
  research_question: optionalText(2000),
  discipline: optionalText(160),
  language: z.enum(SUPPORTED_LANGUAGES),
});
type Values = z.input<typeof schema>;

export interface ProjectFormDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** Edit this project; create a new one when absent. */
  project?: Project | undefined;
  onCreated?: (project: Project) => void;
}

const FIELDS = ['title', 'research_question', 'discipline', 'language'] as const;

/** The "New project" form (spec 5.3) and the edit form, in one dialog. */
export function ProjectFormDialog({
  open,
  onOpenChange,
  project,
  onCreated,
}: ProjectFormDialogProps) {
  const { t } = useTranslation(['projects', 'common']);
  const { user } = useAuth();
  const create = useCreateProject();
  const update = useUpdateProject(project?.id ?? '');
  const pending = create.isPending || update.isPending;

  const defaults = (): Values => ({
    title: project?.title ?? '',
    research_question: project?.research_question ?? '',
    discipline: project?.discipline ?? user?.discipline ?? '',
    language: project?.language ?? (isSupportedLanguage(user?.locale) ? user.locale : 'en'),
  });
  const { register, handleSubmit, reset, setError, formState } = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: defaults(),
    mode: 'onTouched',
  });
  const fieldError = useFieldError(formState);

  // Fresh values every time it opens (another project, or after a cancel).
  useEffect(() => {
    if (open) reset(defaults());
    // eslint-disable-next-line react-hooks/exhaustive-deps -- only when opening
  }, [open, project?.id]);

  const onSubmit = handleSubmit((values) => {
    const body = {
      title: values.title,
      research_question: values.research_question || null,
      discipline: values.discipline || null,
      language: values.language,
    };
    const onError = (error: unknown) => {
      if (!applyServerFieldErrors(error, setError, FIELDS)) toastError(error, t);
    };
    if (project) {
      update.mutate(body, {
        onSuccess: () => {
          toast({ tone: 'success', title: t('toast.saved') });
          onOpenChange(false);
        },
        onError,
      });
    } else {
      create.mutate(body, {
        onSuccess: (created) => {
          toast({ tone: 'success', title: t('toast.created') });
          onOpenChange(false);
          onCreated?.(created);
        },
        onError,
      });
    }
  });

  const formId = project ? `project-form-${project.id}` : 'project-form-new';

  return (
    <Dialog
      open={open}
      onOpenChange={onOpenChange}
      dismissible={!pending}
      title={project ? t('form.edit_title') : t('form.create_title')}
      description={project ? undefined : t('form.create_description')}
      footer={
        <>
          <Button variant="secondary" onClick={() => onOpenChange(false)} disabled={pending}>
            {t('common:ui.cancel')}
          </Button>
          <Button type="submit" form={formId} loading={pending}>
            {project ? t('form.save') : t('form.create')}
          </Button>
        </>
      }
    >
      <form id={formId} onSubmit={onSubmit} noValidate className="flex flex-col gap-4">
        <Input
          label={t('form.title')}
          placeholder={t('form.title_placeholder')}
          required
          autoComplete="off"
          error={fieldError(formState.errors.title)}
          {...register('title')}
        />
        <Textarea
          label={t('form.question')}
          hint={t('form.question_hint')}
          rows={3}
          error={fieldError(formState.errors.research_question)}
          {...register('research_question')}
        />
        <div className="grid gap-4 sm:grid-cols-2">
          <Input
            label={t('form.discipline')}
            placeholder={t('form.discipline_placeholder')}
            autoComplete="off"
            error={fieldError(formState.errors.discipline)}
            {...register('discipline')}
          />
          <Select
            label={t('form.language')}
            options={SUPPORTED_LANGUAGES.map((code) => ({
              value: code,
              label: t(`languages.${code}`),
            }))}
            error={fieldError(formState.errors.language)}
            {...register('language')}
          />
        </div>
        <p className="-mt-2 text-xs text-muted">{t('form.language_hint')}</p>
      </form>
    </Dialog>
  );
}
