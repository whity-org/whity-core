/** @jest-environment node */
/** A hung test run ends and names what it hung on, and a failure about an element cannot hang it (WHIT-2001). */
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import path from 'node:path';

const web = path.resolve(__dirname, '..');

/** Runs in a plain Node, because both files are loaded by Jest itself and not by a test. */
const run = (script: string) => execFileSync(process.execPath, ['--input-type=module', '-e', script], { cwd: web, encoding: 'utf8' });

describe('what ends a hung run', () => {
  it('names only the files still running, then stops as failed', () => {
    const said = run(`
      import Reporter from './jest.unfinished-reporter.mjs';
      const said = [];
      const reporter = new Reporter({ rootDir: '/r' }, { minutes: 0.0005, write: (text) => said.push(text), stop: (code) => { console.log(JSON.stringify({ code, said: said.join('') })); } });
      reporter.onRunStart();
      reporter.onTestFileStart({ path: '/r/__tests__/done.test.ts' });
      reporter.onTestFileStart({ path: '/r/__tests__/stuck.test.ts' });
      reporter.onTestFileResult({ path: '/r/__tests__/done.test.ts' });
      setTimeout(() => {}, 200);
    `);
    const { code, said: text } = JSON.parse(said) as { code: number; said: string };
    expect(code).toBe(1);
    expect(text).toContain('::error title=Jest hung::');
    expect(text).toContain('stuck.test.ts (running for');
    expect(text).not.toContain('done.test.ts');
  });

  it('drops an element from a failed assertion, and keeps plain values and the message', () => {
    const said = run(`
      import Environment from './jest.environment.js';
      const page = {}; page.itself = page;
      const about = { message: 'kept', matcherResult: { actual: page, expected: 'plain' } };
      await Environment.prototype.handleTestEvent.call({}, { name: 'test_fn_failure', error: about });
      console.log(JSON.stringify(about));
    `);
    expect(JSON.parse(said)).toEqual({ message: 'kept', matcherResult: { actual: '(see the message)', expected: 'plain' } });
  });

  it.each(['automated-tests', 'e2e', 'security-scan', 'mutation-testing', 'backup-restore-drill'])('gives every job in %s.yml a time limit', (name) => {
    const workflow = readFileSync(path.join(web, '..', '.github', 'workflows', `${name}.yml`), 'utf8');
    const jobs = workflow.slice(workflow.search(/^jobs:/m)).split(/^ {2}(?=[a-z0-9_-]+:\s*$)/m).slice(1);
    expect(jobs.length).toBeGreaterThan(0);
    expect(jobs.filter((job) => !/^ {4}timeout-minutes: \d+/m.test(job)).map((job) => job.split(':')[0])).toEqual([]);
  });
});
