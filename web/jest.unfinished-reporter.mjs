/**
 * Stops a hung run and says which test files never finished (WHIT-2001).
 *
 * Jest prints a file only once it is done, so a hung run's log ends in a pass and names
 * nothing. With JEST_LIMIT_MINUTES set, as CI does, this reporter lists what is still
 * running when that time is up and ends the run as failed. The job's own limit in
 * automated-tests.yml is higher, so this list is always printed first.
 */
import path from 'node:path';

export default class UnfinishedReporter {
  constructor(globalConfig, options = {}) {
    this.root = globalConfig.rootDir;
    this.minutes = Number(options.minutes ?? process.env.JEST_LIMIT_MINUTES ?? 0);
    this.stop = options.stop ?? ((code) => process.exit(code));
    this.write = options.write ?? ((text) => process.stderr.write(text));
    this.running = new Map();
  }

  onRunStart() {
    if (!(this.minutes > 0)) return;
    this.timer = setTimeout(() => this.giveUp(), this.minutes * 60_000);
    this.timer.unref();
  }

  onTestFileStart(test) {
    this.running.set(test.path, Date.now());
  }

  onTestFileResult(test) {
    this.running.delete(test.path);
  }

  onRunComplete() {
    clearTimeout(this.timer);
  }

  giveUp() {
    const files = [...this.running].map(
      ([file, since]) => `${path.relative(this.root, file).replaceAll('\\', '/')} (running for ${Math.round((Date.now() - since) / 1000)} s)`
    );
    const what = files.length > 0 ? `Not finished: ${files.join(', ')}` : 'No test file was running, so Jest itself did not end';
    this.write(`\n::error title=Jest hung::Jest was still running after ${this.minutes} minutes. ${what}\n`);
    this.stop(1);
  }
}
