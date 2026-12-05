import { X } from 'lucide-react';
import {
  useId,
  useRef,
  useState,
  type ClipboardEvent,
  type KeyboardEvent,
  type ReactNode,
} from 'react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import { describedBy, Field } from './Field';

export interface TagInputProps {
  label: ReactNode;
  values: readonly string[];
  onChange: (values: string[]) => void;
  hint?: ReactNode;
  error?: string | undefined;
  placeholder?: string;
  /** Most tags allowed (the API's limit). */
  max?: number;
  maxLength?: number;
  className?: string;
  id?: string;
}

const clean = (value: string) => value.replace(/\s+/g, ' ').trim();

/**
 * A list of short names as removable chips (e.g. a project's disciplines).
 * Enter or a comma adds what's typed; Backspace on an empty field removes the
 * last chip; pasting "a, b" adds both. Duplicates are ignored, case-insensitively.
 */
export function TagInput({
  label,
  values,
  onChange,
  hint,
  error,
  placeholder,
  max = 5,
  maxLength = 80,
  className,
  id,
}: TagInputProps) {
  const { t } = useTranslation();
  const autoId = useId();
  const inputId = id ?? autoId;
  const input = useRef<HTMLInputElement>(null);
  const [draft, setDraft] = useState('');
  const full = values.length >= max;

  const add = (raw: string[]) => {
    const next = [...values];
    for (const item of raw) {
      const name = clean(item).slice(0, maxLength);
      if (
        name &&
        next.length < max &&
        !next.some((existing) => existing.toLowerCase() === name.toLowerCase())
      ) {
        next.push(name);
      }
    }
    if (next.length !== values.length) onChange(next);
    setDraft('');
  };

  const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
    if ((event.key === 'Enter' || event.key === ',') && draft.trim() !== '') {
      event.preventDefault();
      add([draft]);
    } else if (event.key === 'Backspace' && draft === '' && values.length > 0) {
      onChange(values.slice(0, -1));
    }
  };

  const onPaste = (event: ClipboardEvent<HTMLInputElement>) => {
    const text = event.clipboardData.getData('text');
    if (text.includes(',')) {
      event.preventDefault();
      add(text.split(','));
    }
  };

  return (
    <Field id={inputId} label={label} hint={hint} error={error} className={className}>
      <div
        onClick={() => input.current?.focus()}
        className={cn(
          'flex min-h-10 w-full cursor-text flex-wrap items-center gap-1.5 rounded-lg border bg-bg px-1.5 py-1.5 transition-colors pointer-coarse:min-h-11',
          'focus-within:border-primary focus-within:outline-1 focus-within:-outline-offset-1 focus-within:outline-primary',
          error ? 'border-danger' : 'border-border-strong hover:border-muted',
        )}
      >
        {values.map((value) => (
          <span
            key={value}
            className="inline-flex h-7 max-w-full items-center gap-1 rounded-full border border-border bg-surface ps-2.5 pe-1 text-sm text-fg"
          >
            <span className="truncate">{value}</span>
            <button
              type="button"
              onClick={(event) => {
                event.stopPropagation();
                onChange(values.filter((other) => other !== value));
                input.current?.focus();
              }}
              aria-label={t('ui.remove_item', { item: value })}
              className="flex size-5 shrink-0 items-center justify-center rounded-full text-muted transition-colors hover:bg-surface-2 hover:text-fg"
            >
              <X aria-hidden="true" className="size-3.5" />
            </button>
          </span>
        ))}
        <input
          ref={input}
          id={inputId}
          value={draft}
          maxLength={maxLength}
          disabled={full}
          placeholder={full ? undefined : placeholder}
          aria-invalid={error ? true : undefined}
          aria-describedby={describedBy(inputId, hint, error)}
          onChange={(event) => {
            const value = event.target.value;
            if (value.endsWith(',')) add([value.slice(0, -1)]);
            else setDraft(value);
          }}
          onKeyDown={onKeyDown}
          onPaste={onPaste}
          onBlur={() => draft.trim() !== '' && add([draft])}
          className="h-7 min-w-32 flex-1 bg-transparent px-1.5 text-base text-fg outline-none placeholder:text-subtle disabled:hidden sm:text-sm"
        />
      </div>
    </Field>
  );
}
