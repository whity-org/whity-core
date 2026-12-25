/** The server's limit on a person's name (`ChosenName::MAX_LENGTH`). */
export const NAME_MAX_LENGTH = 100;

/**
 * The first name to greet somebody by: "Good morning, Rana". Null while nobody
 * has named them: until then their name is the start of their address, and
 * "Good morning, quiet-42" is worse than no name. An address that is a plain
 * word may well be their name, so that one stays.
 */
export function nameToGreet(
  user: { display_name?: string | null; email?: string | null } | null | undefined,
  question: { kind: string } | null | undefined
): string | null {
  const name = user?.display_name?.trim() ?? '';
  if (name === '' || question?.kind === 'ask') return null;
  if (name === user?.email?.split('@')[0] && !/^\p{L}+$/u.test(name)) return null;
  return name.split(/\s+/)[0];
}
