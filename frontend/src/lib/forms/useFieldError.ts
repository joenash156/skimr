import type { FieldError } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { SERVER_ERROR } from './serverErrors';

/**
 * Turns a react-hook-form error into the text to show: schema messages are
 * i18n keys (common:validation.*); API messages are already translated.
 *
 * Pass the form's `formState` so "This field is required." waits for a submit
 * attempt: moving through an empty field (or to "Continue with Google") never
 * turns it red. Format errors (a bad email) still show on blur.
 */
export function useFieldError(formState?: {
  isSubmitted: boolean;
}): (error: FieldError | undefined) => string | undefined {
  const { t } = useTranslation('common');
  return (error) => {
    if (!error?.message) return undefined;
    if (error.type === SERVER_ERROR) return error.message;
    if (formState && !formState.isSubmitted && error.message === 'validation.required')
      return undefined;
    return t(error.message);
  };
}
