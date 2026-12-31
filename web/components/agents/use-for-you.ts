import { useTranslation } from '@whity/features/i18n';
import type { AgentProposal } from './proposals';

/** "for you in Olive Grove": whom an agent asked for, and the workspace it is for (WHIT-2304). */
export function useForYou(): (proposal: Pick<AgentProposal, 'workspace'>) => string {
  const t = useTranslation('admin');

  return (proposal) =>
    proposal.workspace?.name
      ? // Isolated: a name in the other script keeps its own direction.
        t('approvals.list.forYouIn', 'for you in {workspace}').replace('{workspace}', () => `\u2068${proposal.workspace?.name}\u2069`)
      : t('approvals.list.forYou', 'for you');
}
