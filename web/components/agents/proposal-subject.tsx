/**
 * What a row is about, in one line, such as "INV-2026-0002 · $522.00 · Example
 * Bakery" (WHIT-1641): the same on Home, in the Inbox and on Approvals. Each
 * part stands apart, so the dots between them stay in order in Arabic too.
 */
export function SubjectParts({ subject, after = false }: { subject: string | null | undefined; /** Something precedes it on the line. */ after?: boolean }) {
  return (subject ?? '').split(' · ').filter(Boolean).map((part, index) => (
    <span key={index}>
      {(index > 0 || after) && ' · '}
      <bdi>{part}</bdi>
    </span>
  ));
}
