'use client';

/**
 * Everything a call sends, under a preview of what it changes (WHIT-2008). The
 * preview's words are its tool's own, and may be short on purpose, so the page
 * can't tell which values it left out: it says how many are sent and opens them
 * all. Without a preview the values are on the page already, and this is empty.
 */

import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@whity/ui/collapsible';
import { Icon } from '@whity/ui/icon';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { useDateWords } from './date-words';
import { OtherLanguages } from './other-languages';
import { covered, proposalChanges } from './proposal-changes';
import { impactPlanOf, type AgentProposal } from './proposals';

export function SentInFull({ call, name }: { call: Pick<AgentProposal, 'tool' | 'diff' | 'arguments'>; /** Which one, for a screen reader, where there are several. */ name?: string }) {
  const t = useTranslation('common');
  const language = useFormattingLocale();
  const dates = useDateWords();
  if (!Array.isArray(call.diff) || impactPlanOf(call) !== null) return null;
  const sent = proposalChanges({ tool: call.tool, diff: null, arguments: covered(call.arguments) } as typeof call, language, dates);
  if (sent.length === 0) return null;
  const title = t('agents.sent.title', 'Everything it sends ({n})', { n: sent.length });

  return (
    <Collapsible className="w-full min-w-0 text-sm font-normal" data-slot="sent-in-full">
      <CollapsibleTrigger
        aria-label={name === undefined ? undefined : `${title}: ${name}`}
        className="group inline-flex min-h-8 items-center gap-1 rounded-sm text-start font-medium text-link outline-none focus-visible:ring-2 focus-visible:ring-ring max-sm:min-h-11"
      >
        {title}
        <Icon name="chevron-down" size={16} className="shrink-0 transition-transform group-data-[state=open]:rotate-180" />
      </CollapsibleTrigger>
      <CollapsibleContent className="grid min-w-0 gap-1 pb-1">
        {sent.map((one, index) => (
          <div key={index} className="min-w-0 break-words text-muted-foreground">
            {one.label}: <bdi className="whitespace-pre-wrap text-foreground">{one.after}</bdi>
            <OtherLanguages others={one.others} />
          </div>
        ))}
      </CollapsibleContent>
    </Collapsible>
  );
}
