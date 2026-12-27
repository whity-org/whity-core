'use client';

/** Over every page about one application: which one it is, whose, and who has it now (WHIT-2156). */
import type { ReactNode } from 'react';

export function ReviewHead({ title, by, now, line }: { title: string; by: string; now?: string | null; line?: ReactNode }) {
  return (
    <header data-slot="review-head" className="grid gap-0.5 border-b border-border pb-4 text-base text-foreground">
      <p className="text-lg leading-snug font-semibold break-words">
        <bdi>{title}</bdi>
      </p>
      {by !== '' && <p className="break-words">{by}</p>}
      {(now || line) && (
        <p className="break-words">
          {now && <span className="font-semibold text-link">{now}</span>} {line}
        </p>
      )}
    </header>
  );
}
