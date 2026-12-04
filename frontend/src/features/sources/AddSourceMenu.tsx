import * as RadixMenu from '@radix-ui/react-dropdown-menu';
import { ChevronDown, ClipboardPaste, FileSearch, FileUp, Images, Link2, Plus } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { buttonClass } from '@/components/ui/Button';
import { useAuth } from '@/lib/auth/useAuth';

export type AddSourceKind = 'pdf' | 'images' | 'link' | 'text' | 'find';

interface Option {
  kind: AddSourceKind;
  icon: LucideIcon;
  /** The `features` flag from GET /me that turns it on; PDF is always on. */
  flag?: 'upload_images' | 'add_link' | 'paste_text' | 'discover';
}

const OPTIONS: readonly Option[] = [
  { kind: 'pdf', icon: FileUp },
  { kind: 'images', icon: Images, flag: 'upload_images' },
  { kind: 'link', icon: Link2, flag: 'add_link' },
  { kind: 'text', icon: ClipboardPaste, flag: 'paste_text' },
  { kind: 'find', icon: FileSearch, flag: 'discover' },
];

/**
 * The one "Add source" menu (spec 5.3) with the five ways in. Options whose
 * feature flag is off are hidden (brief B2 task 4), so the menu grows as the
 * super admin turns features on.
 */
export function AddSourceMenu({
  onChoose,
  available,
}: {
  onChoose: (kind: AddSourceKind) => void;
  /** The ways the screen can handle so far; a flag never turns on a dead item. */
  available: readonly AddSourceKind[];
}) {
  const { t } = useTranslation('sources');
  const { user } = useAuth();
  const options = OPTIONS.filter(
    (option) =>
      available.includes(option.kind) && (!option.flag || user?.features[option.flag] === true),
  );

  return (
    <RadixMenu.Root>
      <RadixMenu.Trigger className={buttonClass('primary', 'md')}>
        <Plus aria-hidden="true" className="size-4" />
        {t('add.button')}
        <ChevronDown aria-hidden="true" className="size-4 opacity-70" />
      </RadixMenu.Trigger>
      <RadixMenu.Portal>
        <RadixMenu.Content
          align="end"
          sideOffset={6}
          aria-label={t('add.menu_label')}
          className="z-50 w-72 rounded-card border border-border bg-bg p-1 shadow-popover data-[state=open]:animate-pop-in"
        >
          {options.map(({ kind, icon: Icon }) => (
            <RadixMenu.Item
              key={kind}
              onSelect={() => onChoose(kind)}
              className="flex cursor-pointer items-start gap-3 rounded-[4px] px-2.5 py-2 outline-none select-none data-[highlighted]:bg-surface-2"
            >
              <span className="mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-control border border-border bg-surface text-muted">
                <Icon aria-hidden="true" className="size-4" />
              </span>
              <span className="flex flex-col">
                <span className="text-sm font-medium text-fg">{t(`add.${kind}`)}</span>
                <span className="text-xs text-muted">{t(`add.${kind}_hint`)}</span>
              </span>
            </RadixMenu.Item>
          ))}
        </RadixMenu.Content>
      </RadixMenu.Portal>
    </RadixMenu.Root>
  );
}
