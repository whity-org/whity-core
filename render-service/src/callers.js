'use strict';

/**
 * Who may print here (WHIT-1720): the shared secrets this service accepts, and
 * the name each one belongs to, so several apps can share one renderer.
 *
 *   RENDER_SHARED_SECRET   one secret, as always. Its caller is `default`.
 *   RENDER_SHARED_SECRETS  `name:secret` entries, separated by commas or line
 *                          breaks: `northwind:<64 hex>,sunrise:<64 hex>`.
 *
 * Either one or both. Each app keeps its own secret, so one can be changed or
 * removed without touching the others. To change one without a gap, list the
 * name twice, with the old and the new secret, until the app uses the new one.
 *
 * The NAME is what the limits count by (src/slots.js, the rate limiter) and
 * what the log says. A secret is never logged, and neither is an entry that
 * could not be read, because the part that is wrong may be the secret itself.
 */

const crypto = require('node:crypto');

const MIN_SECRET_LENGTH = 32;
const DEFAULT_CALLER = 'default';
/** Shorter than a secret may be, so a secret put in the name's place is refused, not logged. */
const NAME = /^[A-Za-z0-9][A-Za-z0-9._-]{0,30}$/;

const digest = (value) => crypto.createHash('sha256').update(value, 'utf8').digest();

/**
 * @param {Record<string, string|undefined>} env
 * @returns {{names: string[], problems: string[], identify: (provided: unknown) => string|null}}
 */
function readCallers(env) {
  const accepted = [];
  const problems = [];

  const add = (name, secret, where) => {
    if (secret.length < MIN_SECRET_LENGTH) {
      problems.push(`${where} is shorter than ${MIN_SECRET_LENGTH} characters and is ignored`);
      return;
    }
    const hash = digest(secret);
    const same = accepted.find((entry) => entry.hash.equals(hash));
    if (same) {
      if (same.name !== name) problems.push(`${where} is the same secret as "${same.name}" and counts as that app`);
      return;
    }
    accepted.push({ name, hash });
  };

  const single = env.RENDER_SHARED_SECRET || '';
  if (single !== '') add(DEFAULT_CALLER, single, 'RENDER_SHARED_SECRET');

  (env.RENDER_SHARED_SECRETS || '')
    .split(/[,\r\n]+/)
    .map((entry) => entry.trim())
    .filter((entry) => entry !== '')
    .forEach((entry, i) => {
      const at = entry.indexOf(':');
      const name = entry.slice(0, Math.max(at, 0)).trim();
      if (!NAME.test(name)) {
        problems.push(`RENDER_SHARED_SECRETS entry ${i + 1} is not "name:secret" and is ignored`);
        return;
      }
      add(name, entry.slice(at + 1).trim(), `RENDER_SHARED_SECRETS entry ${i + 1} ("${name}")`);
    });

  return {
    names: [...new Set(accepted.map((entry) => entry.name))],
    problems,
    /** The caller a secret belongs to, or null. Always compares every entry. */
    identify(provided) {
      if (typeof provided !== 'string' || provided === '') return null;
      const hash = digest(provided);
      let found = null;
      for (const entry of accepted) {
        if (crypto.timingSafeEqual(entry.hash, hash)) found = entry.name;
      }
      return found;
    },
  };
}

module.exports = { readCallers, DEFAULT_CALLER, MIN_SECRET_LENGTH };
