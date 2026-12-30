'use client';

import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';

/** Why an approval, a decline or an undo was refused, in the reader's language. */
export function useProposalRefusal(): (answer: unknown, fallback: string) => string {
  const t = useTranslation('common');
  const language = useLanguageCode();
  const words = {
    choose_items: t('proposalRefused.chooseItems', 'This is a list. Open it in Approvals, choose what to keep, then approve.'),
    can_not_wait: t('proposalRefused.canNotWait', 'Nothing was approved. This can’t wait with a new hidden value or a file in it. Undo that change, or decline it and ask again with what you want.'),
    hidden_value_moved: t('proposalRefused.hiddenValueMoved', 'Nothing ran. We can’t tell which hidden value the dots stand for. Undo your change to that list or field, or type the hidden value again.'),
    changed_since_asked: t('proposalRefused.changedSinceAsked', 'Nothing was approved. What this acts on changed after the assistant asked. Ask for it again.'),
    already_gone: t('proposalRefused.alreadyGone', 'It is too late to take this back.'),
    total_mismatch: t('proposalRefused.totalMismatch', 'The total is not what the lines add up to, so it can not be approved. Send it back to be corrected.'),
    preview_failed: t('proposalRefused.previewFailed', 'What this changes could not be shown, so it can not be approved. Try again to see it, or decline it.'),
    tests_failed: t('proposalRefused.testsFailed', 'Its tests failed, so it can not be approved. Decline it, or ask the agent to fix it.'),
    acknowledge_destructive: t('proposalRefused.acknowledgeDestructive', 'This stops showing data people entered. Tick that you understand, then approve.'),
    person_only: t('proposalRefused.personOnly', 'Only a signed-in person can decide this.'),
  };

  return (answer, fallback) => refusedText(answer, language, words, fallback);
}
