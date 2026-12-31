/** @jest-environment jsdom */
import '@testing-library/jest-dom';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { ListReview } from '@/app/(protected)/admin/approvals/list-review';
import { DisplayPreferencesContextProvider } from '@whity/ui/display-preferences';
import { readChoices } from '@/lib/list-review-choices';
import type { AgentProposal, ProposalWords } from '@/components/agents/proposals';

let language = 'en';
jest.mock('@whity/features/i18n', () => ({
  useFormattingLocale: () => language,
  useLanguageCode: () => language,
  useTranslation: () => (_key: string, fallback: string, values?: Record<string, unknown>) =>
    Object.entries(values ?? {}).reduce((text, [name, value]) => text.replace(`{${name}}`, String(value)), fallback),
}));
jest.mock('@/components/agents/date-words', () => ({ useDateWords: () => () => null }));

const words = { arabic: false, unknownAgent: 'An agent', minute: '1 minute', minutes: (n: number) => `${n} minutes`, hour: '1 hour', hours: (n: number) => `${n} hours`, day: '1 day', days: (n: number) => `${n} days` } as ProposalWords;
const LONG = 'Compare the price with last year and agree on the delivery day before paying. '.repeat(6).trim();

type Effects = { money?: string; message?: string; deletes?: string; highPriority?: boolean };

function list(count: number, effects: (item: number) => Effects = () => ({}), over: Partial<AgentProposal> = {}, prints: (item: number) => string = (item) => `f${item}`): AgentProposal {
  const numbers = Array.from({ length: count }, (_, index) => index + 1);
  return {
    id: 7,
    agent: { name: 'Office assistant', nameAr: null },
    status: 'waiting',
    tool: 'tags_add',
    tier: 1,
    summary: 'Create a tag. Write the detail so someone with no context can act on it.',
    permissions: ['tags:write'],
    undoWindowSeconds: 86400,
    arguments: {},
    diff: null,
    toolInfo: { plainName: 'Add a tag', plainNameAr: 'إضافة وسم', named: true, counted: { en: { one: 'Add {n} tag', other: 'Add {n} tags' }, ar: { one: 'إضافة وسم واحد', two: 'إضافة وسمين', few: 'إضافة {n} وسوم', other: 'إضافة {n} وسمًا' } } },
    items: numbers.map((item) => ({ item, name: `Tag ${item}`, arguments: { name: `Tag ${item}`, note: 'Short' }, diff: [{ label: 'name', after: `Tag ${item}` }], status: 'waiting', message: null })),
    listFacts: { place: null, items: numbers.map((item) => ({ item, money: 'no', message: 'no', deletes: 'no', highPriority: false, fingerprint: prints(item), ...effects(item) })) },
    ...over,
  } as unknown as AgentProposal;
}

const approve = jest.fn();
const decline = jest.fn();
const show = (proposal: AgentProposal) => (
  <ListReview proposal={proposal} profileId={3} words={{ ...words, arabic: language === 'ar' }} askedAt="10:42" busy={false} onApprove={approve} onDecline={decline} />
);
const press = (name: string | RegExp) => fireEvent.click(screen.getByRole('button', { name }));

beforeEach(() => {
  language = 'en';
  window.localStorage.clear();
  jest.clearAllMocks();
});

describe('A list an AI app asks for, one thing at a time', () => {
  it('opens with one sentence and the facts, never the text written for AI apps', () => {
    render(show(list(5, (item) => ({ highPriority: item < 3 }))));
    expect(screen.getByRole('heading')).toHaveTextContent('Add 5 tags');
    expect(screen.queryByText(/no context/)).not.toBeInTheDocument();
    expect(screen.getByText('2 are high priority')).toBeInTheDocument();
    expect(screen.getByText('None costs money or sends a message')).toBeInTheDocument();
    expect(screen.getByText('Each can be undone for 1 day')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Approve/ })).not.toBeInTheDocument();
  });

  it('goes through all eleven and approves the ones kept', () => {
    render(show(list(11)));
    press('Go through them');
    for (let item = 1; item <= 11; item += 1) {
      expect(screen.getByRole('heading')).toHaveTextContent(`Tag ${item}`);
      expect(screen.getByRole('heading')).toHaveFocus();
      press(item === 4 ? 'Leave out' : 'Keep');
    }
    expect(screen.getByRole('heading')).toHaveTextContent('Add 10 tags?');
    expect(approve).not.toHaveBeenCalled();
    press('Approve 10');
    expect(approve).toHaveBeenCalledWith([1, 2, 3, 5, 6, 7, 8, 9, 10, 11]);
  });

  it('names a hidden risk first, and does not let it through the short list unopened', () => {
    render(show(list(5, (item) => (item === 4 ? { money: 'yes', deletes: 'yes' } : {}))));
    expect(screen.getByText('1 moves money or orders something: Tag 4')).toBeInTheDocument();
    expect(screen.getByText('1 deletes something: Tag 4')).toBeInTheDocument();
    expect(screen.queryByText(/None costs money/)).not.toBeInTheDocument();
    press('See the short list');
    expect(screen.queryByRole('button', { name: /^Approve/ })).not.toBeInTheDocument();
    expect(screen.getByRole('checkbox', { name: /Tag 4/ })).toBeDisabled();
    expect(screen.getByRole('checkbox', { name: /Tag 1/ })).toBeChecked();
    press('Open: Tag 4');
    expect(screen.getByText('Moves money or orders something')).toBeInTheDocument();
    press('Keep');
    press('Approve 5');
    expect(approve).toHaveBeenCalledWith([1, 2, 3, 4, 5]);
  });

  it('says what it can not tell', () => {
    render(show(list(2, () => ({ message: 'unknown' }))));
    expect(screen.getByText('None costs money')).toBeInTheDocument();
    expect(screen.getByText('Whity can’t tell if these send a message to anyone')).toBeInTheDocument();
    expect(screen.queryByText(/or sends a message/)).not.toBeInTheDocument();
  });

  it('waits until all of it was read when it needs checking first', () => {
    const proposal = list(1, () => ({ message: 'unknown' }), { tier: 2, undoWindowSeconds: null });
    proposal.items![0].arguments = { name: 'Tag 1', detail: LONG };
    render(show(proposal));
    expect(screen.getByText('None of these can be undone in Whity')).toBeInTheDocument();
    press('Go through them');
    expect(screen.getByRole('button', { name: 'Keep' })).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Leave out' })).toBeEnabled();
    expect(screen.queryByText(LONG)).not.toBeInTheDocument();
    press('Read all of it');
    expect(screen.getByText(LONG)).toBeInTheDocument();
    press('Keep');
    press('Approve 1');
    expect(approve).toHaveBeenCalledWith([1]);
  });

  /** A new task as the server answers it: its preview names the project when that is known. */
  const task = (sent: Record<string, unknown>, project: string | null, effects: Effects = {}) => {
    const proposal = list(1, () => effects, { tier: 2, undoWindowSeconds: null });
    proposal.items![0] = {
      ...proposal.items![0],
      name: 'Order the shop sign',
      arguments: { project_id: 'SHOP', text: 'Order the shop sign', detail: LONG, priority: 'high', ...sent },
      diff: [{ label: 'title', after: 'Order the shop sign' }, ...(project === null ? [] : [{ label: 'project', after: project }])],
    };
    return proposal;
  };
  const readAll = () => {
    press('Go through them');
    press('Read all of it');
  };

  it('says nothing twice, and keeps the id for Show technical details', () => {
    const { unmount } = render(show(task({}, 'Shop opening', { highPriority: true })));
    readAll();
    expect(screen.getAllByText('Order the shop sign')).toHaveLength(1);
    expect(screen.getByText('High priority.')).toBeInTheDocument();
    expect(screen.queryByText('Priority')).not.toBeInTheDocument();
    expect(screen.getByText('Shop opening')).toBeInTheDocument();
    expect(screen.queryByText('SHOP')).not.toBeInTheDocument();
    expect(screen.getByText(LONG)).toBeInTheDocument();
    unmount();
    window.localStorage.clear();

    render(
      <DisplayPreferencesContextProvider value={{ textSize: 'standard', showTechnicalDetails: true, animations: 'full', contrast: 'standard', update: () => {} }}>
        {show(task({}, 'Shop opening', { highPriority: true }))}
      </DisplayPreferencesContextProvider>,
    );
    press('Go through them');
    expect(screen.getByText('SHOP')).toBeInTheDocument();
  });

  it('shows whatever differs, and an id with no known name', () => {
    render(show(task({ text: 'Order the shop sign ', priority: 'urgent', category: 'Order the shop sign' }, null, { highPriority: true })));
    readAll();
    expect(screen.getByText('SHOP')).toBeInTheDocument();
    expect(screen.getByText('urgent')).toBeInTheDocument();
    // The heading, the title that differs by a space, and a field that is not a title.
    expect(screen.getAllByText('Order the shop sign')).toHaveLength(3);
  });

  it('shows the priority when nothing on the card says it is high', () => {
    render(show(task({}, 'Shop opening')));
    readAll();
    expect(screen.getByText('high')).toBeInTheDocument();
  });

  it('remembers the choices of somebody who stopped halfway', () => {
    const first = render(show(list(3)));
    press('Go through them');
    press('Leave out');
    first.unmount();
    render(show(list(3)));
    press('Go on: 1 of 3 chosen');
    expect(screen.getByRole('heading')).toHaveTextContent('Tag 2');
    expect(readChoices(3, 7)[1].keep).toBe(false);
    expect(readChoices(4, 7)).toEqual({});
  });

  it('drops the choice of an item that turned out to be risky, although its words are the same', () => {
    const { rerender } = render(show(list(3)));
    press('See the short list');
    rerender(show(list(3, (item) => (item === 2 ? { money: 'yes' } : {}))));
    expect(screen.getByRole('status')).toHaveTextContent('Tag 2');
    press('See the short list');
    expect(screen.getByRole('checkbox', { name: /Tag 2/ })).toBeDisabled();
  });

  it('drops the choice of an item that changed in between, and says which', () => {
    const { rerender } = render(show(list(3)));
    press('See the short list');
    expect(screen.getByRole('button', { name: 'Approve 3' })).toBeInTheDocument();
    rerender(show(list(3, undefined, {}, (item) => (item === 2 ? 'other' : `f${item}`))));
    expect(screen.getByRole('status')).toHaveTextContent('Changed since you chose, so choose again: Tag 2');
    expect(screen.queryByRole('button', { name: /^Approve/ })).not.toBeInTheDocument();
    press('Go on: 2 of 3 chosen');
    expect(screen.getByRole('heading')).toHaveTextContent('Tag 2');
  });

  it('declines them all when nothing is kept', () => {
    render(show(list(1)));
    press('Go through them');
    press('Leave out');
    expect(screen.getByRole('heading')).toHaveTextContent('You left them all out');
    press('Decline all');
    expect(decline).toHaveBeenCalled();
  });

  it('counts the way Arabic does', () => {
    language = 'ar';
    render(show(list(5)));
    expect(screen.getByRole('heading')).toHaveTextContent('إضافة 5 وسوم');
    press('See the short list');
    expect(within(screen.getByRole('list')).getAllByRole('checkbox')).toHaveLength(5);
  });
});
