/**
 * Who asked, for every place that shows a question (WHIT-2282): the real name of
 * the connected app or agent, then the short name the assistant gave itself, in
 * quotation marks. That one is only a label, so it never stands alone.
 */

import type { components } from '@whity/api-client';

type Asked = Pick<components['schemas']['AgentQuestion'], 'agent' | 'askedAs'>;

export function questionAsker(question: Asked, arabic: boolean, unknown: string): string {
  const app = (arabic && question.agent.nameAr) || question.agent.name || unknown;
  if (!question.askedAs) return app;
  // The label keeps its own direction inside the sentence.
  const label = `\u2068${question.askedAs}\u2069`;
  // The mark in front makes an Arabic line start with the app, also when its name is Latin.
  return arabic ? `\u200f${app} («${label}»)` : `${app} (“${label}”)`;
}
