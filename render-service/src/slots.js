'use strict';

/**
 * How many renders run at once (#2674), shared fairly between apps (WHIT-1720).
 *
 * One Chromium serves every caller, so the total is bounded. With one caller
 * that is the whole rule. With several, a caller already printing may take
 * another slot only while one stays free for each app that is not printing, so
 * an app's long jobs never leave another app unable to print at all. That
 * holds as long as there are at least as many slots as apps.
 *
 * A slot is held until the work ENDS, not until the caller hangs up: a render
 * goes on using Chromium after its caller gave up waiting, and a slot handed
 * out again by then would not bound anything.
 */
class RenderSlots {
  /**
   * @param {number} max
   * @param {string[]} callers every configured caller's name
   */
  constructor(max, callers) {
    this.max = max;
    this.callers = callers;
    this.active = new Map();
  }

  /** @returns {(() => void)|null} the release, or null when there is no slot for this caller now. */
  acquire(caller) {
    let total = 0;
    for (const n of this.active.values()) total += n;
    const mine = this.active.get(caller) || 0;
    const reserved = mine === 0 ? 0 : this.callers.filter((c) => c !== caller && !this.active.get(c)).length;
    if (total + reserved >= this.max) return null;

    this.active.set(caller, mine + 1);
    let released = false;
    return () => {
      if (released) return;
      released = true;
      const left = this.active.get(caller) - 1;
      if (left > 0) this.active.set(caller, left);
      else this.active.delete(caller);
    };
  }
}

module.exports = { RenderSlots };
