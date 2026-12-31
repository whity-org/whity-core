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
    changed: t('proposalRefused.changed', 'Nothing was approved. Something in it changed after you read it. Read it again.'),
    already_gone: t('proposalRefused.alreadyGone', 'It is too late to take this back.'),
    total_mismatch: t('proposalRefused.totalMismatch', 'The total is not what the lines add up to, so it can not be approved. Send it back to be corrected.'),
    preview_failed: t('proposalRefused.previewFailed', 'What this changes could not be shown, so it can not be approved. Try again to see it, or decline it.'),
    tests_failed: t('proposalRefused.testsFailed', 'Its tests failed, so it can not be approved. Decline it, or ask the agent to fix it.'),
    acknowledge_destructive: t('proposalRefused.acknowledgeDestructive', 'This stops showing data people entered. Tick that you understand, then approve.'),
    no_longer_waiting: t('proposalRefused.noLongerWaiting', 'This is no longer waiting. It was decided already, or its time ran out.'),
    hidden_values_removed: t('proposalRefused.hiddenValuesRemoved', 'Nothing ran. This request is finished and its hidden values were removed. Ask the app to send it again.'),
    could_not_read: t('proposalRefused.couldNotRead', 'Nothing was approved. What it acts on could not be read just now. Try again.'),
    could_not_queue: t('proposalRefused.couldNotQueue', 'Nothing was approved. It could not be put in line to go. Try again.'),
    agent_paused: t('proposalRefused.agentPaused', 'This agent is paused, so nothing can run. Resume the agent, then approve this.'),
    agent_not_granted: t('proposalRefused.agentNotGranted', 'This agent is no longer granted for you, so nothing can run.'),
    connection_ended: t('proposalRefused.connectionEnded', 'This connection was disconnected or has expired, so nothing can run. Decline it, or connect again and ask again.'),
    connection_not_allowed: t('proposalRefused.connectionNotAllowed', 'This connection may not do anything here any more, so nothing can run. Decline it, or connect again and ask again.'),
    left_workspace: t('proposalRefused.leftWorkspace', 'You are not in this workspace any more, so nothing can run.'),
    decline_is_final: t('proposalRefused.declineIsFinal', 'This decline can no longer be undone.'),
    person_only: t('proposalRefused.personOnly', 'Only a signed-in person can decide this.'),
    undo_gone: t('proposalRefused.undoGone', 'This is no longer here, so there is nothing to undo.'),
    undone_already: t('proposalRefused.undoneAlready', 'This was already undone.'),
    undo_late: t('proposalRefused.undoLate', 'The time to undo this has ended.'),
    undo_none: t('proposalRefused.undoNone', 'This can’t be undone.'),
    undo_changed: t('proposalRefused.undoChanged', 'It wasn’t undone. It has changed since, or can’t be read any more.'),
    undo_not_allowed: t('proposalRefused.undoNotAllowed', 'It wasn’t undone, because you may not make this change any more.'),
    undo_refused: t('proposalRefused.undoRefused', 'It wasn’t undone. Undoing it was refused. Open the record and change it there.'),
  };

  return (answer, fallback) => refusedText(answer, language, words, fallback);
}
