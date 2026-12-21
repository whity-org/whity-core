'use client';

/**
 * The form's title and description, in full while they are at its start. Further in,
 * that room goes to the questions and the title is only read out (WHIT-1709).
 */

import { FormHeader } from '@whity/features/forms';

export function FormHeading({ atStart, ...header }: { atStart: boolean } & React.ComponentProps<typeof FormHeader>) {
  if (atStart) return <FormHeader {...header} />;

  return (
    <h1 className="sr-only" dir={header.content?.dir} lang={header.content?.lang}>
      {header.title}
    </h1>
  );
}
