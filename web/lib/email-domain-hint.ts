/**
 * "Did you mean …?" for an email address typed against a workspace's public
 * list of sign-up domains (WHIT-1686).
 *
 * People type `name@learnco.edu.com` for `learnco.edu.jo`, or drop a letter.
 * The sign-in, join and form pages already know the public list, so the check
 * runs in the browser against that list only: it never asks the server about
 * an address.
 */

/** Edit distance between two short strings (insert, delete, replace). */
export function editDistance(a: string, b: string): number {
  if (a === b) return 0;
  let previous = Array.from({ length: b.length + 1 }, (_, i) => i);
  for (let i = 1; i <= a.length; i++) {
    const current = [i];
    for (let j = 1; j <= b.length; j++) {
      current[j] = Math.min(
        previous[j] + 1,
        current[j - 1] + 1,
        previous[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1)
      );
    }
    previous = current;
  }
  return previous[b.length];
}

/** The domains as people write them: `@a.example.edu`, `@b.example.edu`. */
export function domainList(domains: readonly string[]): string {
  return domains.map((domain) => `@${domain}`).join(', ');
}

/**
 * The address with an allowed domain in place of a near miss, or null.
 *
 * A near miss shares its first label with an allowed domain (a wrong ending,
 * `learnco.edu.com`), or is a small edit away from one (one edit for a short
 * domain, two from eight letters). Nothing is suggested while the domain is
 * still being typed (a start of an allowed one), for a domain on the list, or
 * when two allowed domains are equally close.
 */
export function suggestEmail(email: string, domains: readonly string[]): string | null {
  const at = email.lastIndexOf('@');
  if (at <= 0 || domains.length === 0) return null;
  const local = email.slice(0, at).trim();
  const typed = email.slice(at + 1).trim().toLowerCase();
  if (local === '' || !typed.includes('.') || typed.endsWith('.')) return null;
  const allowed = domains.map((domain) => domain.toLowerCase());
  if (allowed.includes(typed) || allowed.some((domain) => domain.startsWith(typed))) return null;

  const typedFirst = typed.split('.')[0];
  let best: string | null = null;
  let bestScore = Infinity;
  let tie = false;
  for (const domain of allowed) {
    const distance = editDistance(typed, domain);
    const limit = domain.length >= 8 ? 2 : 1;
    const sameFirst = typedFirst !== '' && typedFirst === domain.split('.')[0];
    if (distance > limit && !sameFirst) continue;
    // A close spelling beats a shared first label.
    const score = distance <= limit ? distance : 100 + distance;
    if (score < bestScore) {
      best = domain;
      bestScore = score;
      tie = false;
    } else if (score === bestScore) {
      tie = true;
    }
  }

  return best !== null && !tie ? `${local}@${best}` : null;
}
