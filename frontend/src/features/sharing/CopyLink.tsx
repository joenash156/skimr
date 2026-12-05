import { Check, Copy } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/Button';
import { Input } from '@/components/ui/Input';

/** A read-only link with a copy button: invitation links (F18) and public pages (F19). */
export function CopyLink({ label, link }: { label: string; link: string }) {
  const { t } = useTranslation('sharing');
  const [copied, setCopied] = useState(false);
  const timer = useRef<ReturnType<typeof setTimeout>>(undefined);

  useEffect(() => () => clearTimeout(timer.current), []);

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(link);
      setCopied(true);
      clearTimeout(timer.current);
      timer.current = setTimeout(() => setCopied(false), 2000);
    } catch {
      // No clipboard access (old browser, permissions): the link stays selectable.
    }
  };

  return (
    <div className="flex items-center gap-2">
      <Input
        label={label}
        hideLabel
        readOnly
        value={link}
        onFocus={(event) => event.target.select()}
        className="min-w-0 flex-1"
      />
      <Button size="sm" variant="secondary" onClick={() => void copy()}>
        {copied ? (
          <Check aria-hidden="true" className="size-4" />
        ) : (
          <Copy aria-hidden="true" className="size-4" />
        )}
        {copied ? t('invite.copied') : t('invite.copy')}
      </Button>
    </div>
  );
}
