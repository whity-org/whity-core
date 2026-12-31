/**
 * M.34, M.35: everybody has their own picture, and it is the same one on every
 * screen. The rule is `personSeed` in @whity/ui/avatar; this file checks that
 * every place that draws a person says who it is.
 */
import fs from 'node:fs';
import path from 'node:path';
import ts from 'typescript';
import { render, screen } from '@testing-library/react';
import { ActorChip } from '@whity/ui/actor-chip';
import { Avatar } from '@whity/ui/avatar';
import { taskPersonId } from '@/components/tasks/task-types';

const REPO = path.resolve(__dirname, '../..');
const ROOTS = ['web/app', 'web/components', 'web/lib', 'packages/ui/src', 'packages/features/src'];

/** Places where only a name is known, so the letters stay. Each says why. */
const ONLY_A_NAME: Record<string, string> = {
  'web/components/meetings/meeting-screen.tsx: guest.attendee_name ?? \'\'': 'a guest typed in by hand: nobody the workspace knows',
};

const WHO = ['personId', 'contactId', 'pattern'];

function files(dir: string): string[] {
  return fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
    const at = path.join(dir, entry.name);
    if (entry.isDirectory()) return entry.name === 'node_modules' || entry.name === '__tests__' ? [] : files(at);
    return entry.name.endsWith('.tsx') && !/\.(stories|test)\.tsx$/.test(entry.name) ? [at] : [];
  });
}

/** Every person drawn without saying who, as `file: name`. */
function peopleWithoutWho(file: string, text: string): string[] {
  const source = ts.createSourceFile(file, text, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  const found: string[] = [];
  const visit = (node: ts.Node): void => {
    if (ts.isJsxSelfClosingElement(node) || ts.isJsxOpeningElement(node)) {
      const tag = node.tagName.getText(source);
      if (tag === 'Avatar' || tag === 'ActorChip') {
        const given = new Map(
          node.attributes.properties.filter(ts.isJsxAttribute).map((a) => [a.name.getText(source), a.initializer] as const),
        );
        const kind = given.get('kind');
        const notAPerson = kind !== undefined && ts.isStringLiteral(kind) && kind.text !== 'person';
        const who = WHO.some((prop) => given.has(prop) && given.get(prop)?.getText(source) !== '{null}');
        if (!notAPerson && !who) {
          const name = given.get('name');
          const words = name && ts.isJsxExpression(name) ? (name.expression?.getText(source) ?? '') : (name?.getText(source) ?? '');
          found.push(`${file}: ${words}`);
        }
      }
    }
    ts.forEachChild(node, visit);
  };
  visit(source);
  return found;
}

describe('everybody’s picture', () => {
  it('is drawn from who they are on every screen, never left to their letters', () => {
    const found = ROOTS.flatMap((root) =>
      files(path.join(REPO, root)).flatMap((at) =>
        peopleWithoutWho(path.relative(REPO, at).split(path.sep).join('/'), fs.readFileSync(at, 'utf8')),
      ),
    );
    // Pass personId (or contactId). Only when nothing but a name is known, add the place to ONLY_A_NAME with the reason.
    expect(found.sort()).toEqual(Object.keys(ONLY_A_NAME).sort());
  });

  it('catches a new person drawn from a name alone', () => {
    expect(peopleWithoutWho('new.tsx', '<Avatar name={p.name} size={20} />')).toEqual(['new.tsx: p.name']);
    expect(peopleWithoutWho('new.tsx', '<Avatar name={p.name} personId={null} />')).toHaveLength(1);
    expect(peopleWithoutWho('new.tsx', '<ActorChip name={p.name} />')).toHaveLength(1);
    expect(peopleWithoutWho('new.tsx', '<><Avatar name={p.name} personId={p.id} /><Avatar kind="agent" name="Helper" /></>')).toEqual([]);
  });

  it('never takes an email address as the seed', () => {
    const wrong = ROOTS.flatMap((root) => files(path.join(REPO, root))).filter((at) =>
      /\b(personId|contactId|pattern)=\{[^}]*email/i.test(fs.readFileSync(at, 'utf8')),
    );
    expect(wrong).toEqual([]);
  });

  it('is the same picture for the same person, whether their id is a number or text', () => {
    render(
      <>
        <Avatar name="Rana Haddad" personId={42} size={32} />
        <Avatar name="Rana H." personId="42" size={20} />
        <Avatar name="Rana Haddad" personId={43} size={32} />
      </>,
    );
    const drawn = screen.getAllByRole('img').map((a) => a.querySelector('svg[data-slot="avatar-pattern"]')?.innerHTML);
    expect(drawn[0]).toBeTruthy();
    expect(drawn[1]).toBe(drawn[0]);
    expect(drawn[2]).not.toBe(drawn[0]);
  });

  it('shows a customer as in Contacts, also when they have an account', () => {
    render(
      <>
        <Avatar name="Omar Saleh" contactId={7} personId={42} />
        <Avatar name="Omar Saleh" pattern="contact-7" />
      </>,
    );
    const [a, b] = screen.getAllByRole('img').map((x) => x.innerHTML);
    expect(a).toBe(b);
  });

  it('keeps the letters when only a name is known', () => {
    render(<Avatar name="Lina Aziz" personId={null} />);
    expect(screen.getByRole('img', { name: 'Lina Aziz' })).toHaveTextContent('LA');
  });

  it('gives the name chip the same picture, and says the name once', () => {
    const { container } = render(<ActorChip name="Rana Haddad" personId={42} />);
    expect(container.querySelector('svg[data-slot="avatar-pattern"]')).not.toBeNull();
    expect(screen.queryByRole('img')).toBeNull();
  });

  it('reads a task’s person from Taskaat’s reference, and nobody from an agent’s', () => {
    expect(taskPersonId({ kind: 'person', ref: 'whity:3:person:42' })).toBe('42');
    expect(taskPersonId({ kind: 'agent', ref: 'whity:3:agent:42' })).toBeNull();
    expect(taskPersonId({ kind: 'person', ref: null })).toBeNull();
  });
});
