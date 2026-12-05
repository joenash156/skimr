import * as RadixTabs from '@radix-ui/react-tabs';
import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';

export interface TabItem {
  value: string;
  label: string;
  content: ReactNode;
  disabled?: boolean;
}

export interface TabsProps {
  items: readonly TabItem[];
  /** Accessible name for the tab list, e.g. "Settings sections". */
  label: string;
  value?: string;
  defaultValue?: string;
  onValueChange?: (value: string) => void;
  className?: string;
}

/**
 * In-page tabs (arrow keys move between tabs): a rounded pill bar like the
 * project workspace's URL tabs. Below 640 px the list scrolls sideways (spec 14.3).
 */
export function Tabs({ items, label, value, defaultValue, onValueChange, className }: TabsProps) {
  const controlled =
    value !== undefined ? { value } : { defaultValue: defaultValue ?? items[0]?.value };
  return (
    <RadixTabs.Root
      {...controlled}
      {...(onValueChange ? { onValueChange } : {})}
      className={cn('flex flex-col gap-4', className)}
    >
      <RadixTabs.List
        aria-label={label}
        className="inline-flex max-w-full gap-0.5 self-start overflow-x-auto rounded-full border border-border bg-surface p-1 [scrollbar-width:none]"
      >
        {items.map((item) => (
          <RadixTabs.Trigger
            key={item.value}
            value={item.value}
            disabled={item.disabled}
            className={cn(
              'flex h-8 shrink-0 items-center rounded-full px-3.5 text-sm font-medium whitespace-nowrap text-muted transition-colors pointer-coarse:h-11',
              'hover:bg-surface-2 hover:text-fg',
              'data-[state=active]:bg-bg data-[state=active]:text-fg data-[state=active]:shadow-[0_0_0_1px_var(--border),0_1px_2px_rgb(0_0_0/0.06)]',
              'disabled:pointer-events-none disabled:opacity-50',
            )}
          >
            {item.label}
          </RadixTabs.Trigger>
        ))}
      </RadixTabs.List>
      {items.map((item) => (
        <RadixTabs.Content key={item.value} value={item.value}>
          {item.content}
        </RadixTabs.Content>
      ))}
    </RadixTabs.Root>
  );
}
