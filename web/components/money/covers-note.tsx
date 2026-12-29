'use client';

/**
 * Which branches a money screen covers, for someone who works with some of
 * them (WHIT-2181), so part of the company never looks like all of it.
 * Nothing for people who see the whole company.
 */

import { Icon } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';

export function CoversNote({ covers }: { covers: { id: number; name: string }[] | null | undefined }) {
  const t = useTranslation('admin');
  if (!covers) return null;
  // Each name keeps its own direction inside the sentence.
  const branches = covers.map((branch) => `\u2068${branch.name}\u2069`).join(t('money.covers.comma', ', '));
  return (
    <p className="m-0 flex items-start gap-2 text-sm text-muted-foreground" data-testid="covers-note">
      <Icon name="info" size={16} className="mt-0.5 shrink-0" />
      <span>
        {covers.length === 0
          ? t('money.covers.none', 'You have no branches to see here yet.')
          : t('money.covers.only', 'Only {branches}, not the whole company. Records without a branch aren’t included.', { branches })}
      </span>
    </p>
  );
}
