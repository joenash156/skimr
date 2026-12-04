import { Construction } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { EmptyState } from '@/components/ui/EmptyState';

/** A workspace tab built in a later batch (R2-R5), so every tab URL already works. */
export function ComingSoonTab() {
  const { t } = useTranslation('projects');
  return (
    <EmptyState
      icon={Construction}
      title={t('workspace.coming_title')}
      description={t('workspace.coming_body')}
    />
  );
}
