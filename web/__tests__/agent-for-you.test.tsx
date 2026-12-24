/** WHIT-1776 — an agent acting for the reader: "for you" is one phrase, so Arabic can say نيابةً عنك. */

import { render, screen } from '@testing-library/react';
import { ActorChip } from '@whity/ui/actor-chip';
import { actionActivity, proposalActivity, type AgentAction, type AgentProposal, type ProposalWords } from '@/components/agents/proposals';
import { AgentActivity } from '@whity/ui/agent-activity';

const ARABIC = { for: 'نيابةً عن', forYou: 'نيابةً عنك' };

it('names another person, and speaks to the reader', () => {
  const { rerender } = render(<ActorChip kind="agent" name="Study helper" onBehalfOf="Rana" />);
  expect(screen.getByText('for Rana')).toBeInTheDocument();
  rerender(<ActorChip kind="agent" name="Study helper" onBehalfOf />);
  expect(screen.getByText('for you')).toBeInTheDocument();
  rerender(<ActorChip kind="agent" name="مساعد الدراسة" onBehalfOf="رنا" labels={ARABIC} />);
  expect(screen.getByText('نيابةً عن رنا')).toBeInTheDocument();
  rerender(<ActorChip kind="agent" name="مساعد الدراسة" onBehalfOf labels={ARABIC} />);
  expect(screen.getByText('نيابةً عنك')).toBeInTheDocument();
});

it('says it on the timeline too, never "for" and "you" apart', () => {
  const words = { arabic: true, unknownAgent: 'مساعد', asked: '{summary}', approved: '{summary}', declined: '{summary}', acted: '{summary}' } as ProposalWords;
  const row = { id: 1, agent: { name: 'Study helper', nameAr: null }, summary: 'x', tool: 'x', status: 'waiting', createdAt: '2026-12-22 09:00:00' };
  const time = () => '09:00';
  render(
    <AgentActivity
      label="اليوم"
      labels={ARABIC}
      items={[
        ...proposalActivity([row as unknown as AgentProposal], { words, you: 'أنت', time }),
        ...actionActivity([{ ...row, status: 'done' } as unknown as AgentAction], { words, time, extra: () => undefined }),
      ]}
    />,
  );
  expect(screen.getAllByText('نيابةً عنك')).toHaveLength(2);
  expect(screen.queryByText(/عن أنت/)).not.toBeInTheDocument();
});
