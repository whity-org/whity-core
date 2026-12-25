/* eslint-disable @typescript-eslint/no-require-imports -- Jest loads this as CommonJS, outside the transform. */
/**
 * jsdom, with one guard (WHIT-2001): a failed assertion about an element fails, and never hangs.
 *
 * `expect(document.activeElement).toBe(box)` keeps both elements on the error it throws. Jest
 * sends that error from the worker to the main process, and an element leads to its whole page:
 * React's tree, every listener, the window. Copying all of it can take hours, with nothing in
 * the log, so one failed test held a runner for four hours. The message is already written by
 * then, so the elements themselves are dropped and nothing a reader sees is lost.
 */
const { TestEnvironment } = require('jest-environment-jsdom');

const small = (value) => value === null || (typeof value !== 'object' && typeof value !== 'function');

function withoutObjects(error) {
  const result = error !== null && typeof error === 'object' ? error.matcherResult : undefined;
  if (result === undefined || result === null) return;
  for (const side of ['actual', 'expected']) {
    if (!small(result[side])) result[side] = '(see the message)';
  }
}

module.exports = class extends TestEnvironment {
  async handleTestEvent(event) {
    if (event.name !== 'test_fn_failure' && event.name !== 'hook_failure' && event.name !== 'error') return;
    withoutObjects(event.error);
  }
};
