'use client';

import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';
import { refusalText } from './workspace-agents';

/** Why an agent could not be saved, in the reader's language (#3480). English readers keep the server's list. */
export function useAgentRefusal(): (answer: unknown, fallback: string, status?: number) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return (answer, fallback, status) => {
    if (language === 'en') return refusalText(answer, fallback);
    const details = (answer as { details?: { field?: unknown; max?: unknown } } | null | undefined)?.details;
    const fields: Record<string, string> = {
      name: t('agents.field.name', 'Role name'),
      name_ar: t('agents.field.nameAr', 'Role name in Arabic'),
      role: t('agents.field.roleLine', 'Role, in one line'),
      role_ar: t('agents.field.roleLineAr', 'Role in Arabic, in one line'),
      instructions: t('agents.field.instructions', 'Instructions'),
      instructions_ar: t('agentRefused.field.instructionsAr', 'Arabic instructions'),
    };
    const words = {
      not_allowed: t('agentRefused.notAllowed', 'You don’t have the permission for this. Ask an administrator.'),
      rate_limited: t('agentRefused.tooManyTries', 'Too many tries. Wait a few minutes, then try again.'),
      ask_first_required: t('agentRefused.askFirstRequired', 'This workspace makes every AI app ask first, so this can’t be turned off.'),
      agent_too_long: t('agentRefused.tooLong', '{field} is too long. The most is {max} characters.', { field: fields[String(details?.field)] ?? '', max: Number(details?.max ?? 0) }),
      agent_no_name: t('agentRefused.noName', 'Give the agent a name.'),
      agent_document_gone: t('agentRefused.documentGone', 'A document you chose isn’t here any more, or you can’t read it. Take it off the list.'),
      agent_gone: t('agentRefused.gone', 'This agent is no longer here.'),
      agent_slug_taken: t('agentRefused.slugTaken', 'Another agent here already uses this short name.'),
      agent_preset_gone: t('agentRefused.presetGone', 'This ready-made agent is no longer offered. Choose another one.'),
      agent_used_already: t('agentRefused.usedAlready', 'You already use this agent.'),
      agent_paused: t('agentRefused.paused', 'This agent is paused, so it can’t connect. Somebody who manages agents can resume it.'),
      key_no_name: t('agentRefused.keyNoName', 'Give the key a name.'),
      key_name_long: t('agentRefused.keyNameLong', 'The key’s name is too long. Choose a shorter one.'),
      agent_invalid: t('agentRefused.invalid', 'Something in this agent can’t be saved. Check what you changed.'),
    };
    // With no words for it, the whole list of reasons beats the one sentence above it.
    return refusedText({ ...(answer as object | null), error: refusalText(answer, fallback) }, language, words, fallback, status);
  };
}
