/**
 * Editor milestone M2: the screen saves the draft a moment after typing
 * stops, with the version it edited; a conflict stops saving and offers the
 * newer version instead of overwriting it; a failed save is retried.
 */
import { readFileSync } from 'fs';
import { join } from 'path';
import { act, fireEvent, render, screen } from '@testing-library/react';

import { DocumentEditorScreen, TITLE_MAX, type DocumentEditorAdapter, type SaveResult } from '@whity/features/document-editor';
import { SAMPLE_DOCUMENT } from '@whity/ui/editor/sample';
import type { ResolvedDocumentTheme, WhityDocument } from '@whity/ui/editor/contract';

let lastOnChange: ((doc: WhityDocument) => void) | null = null;
let lastServices: unknown = 'not rendered';
let lastProps: Record<string, unknown> = {};

// The editor itself is covered by editor-*.test.ts; here only its onChange matters.
jest.mock('@whity/ui/editor/doc-editor', () => ({
  DocEditor: (props: { document: WhityDocument; onChange: (d: WhityDocument) => void; save?: { state: string }; services?: unknown }) => {
    lastOnChange = props.onChange;
    lastServices = props.services;
    lastProps = props as unknown as Record<string, unknown>;
    return <div data-testid="editor" data-save={props.save?.state ?? ''}>{props.document.title}</div>;
  },
}));

function adapter(saves: Array<SaveResult | Error>) {
  const calls: Array<{ title: string | undefined; version: number }> = [];
  const a: DocumentEditorAdapter = {
    load: jest.fn(async () => ({ document: SAMPLE_DOCUMENT, version: 4 })),
    save: jest.fn(async (_id, patch, version) => {
      calls.push({ title: patch.title, version });
      const next = saves.shift();
      if (next instanceof Error) throw next;
      return next ?? { ok: true, version: version + 1, updatedAt: '2026-10-29T14:05:00Z' };
    }),
  };
  return { a, calls };
}

async function mount(a: DocumentEditorAdapter) {
  render(<DocumentEditorScreen id="7" adapter={a} canEdit />);
  await act(async () => {});
  expect(screen.getByTestId('editor')).toBeTruthy();
}

const edit = (title: string) => act(() => lastOnChange?.({ ...SAMPLE_DOCUMENT, title }));

beforeEach(() => jest.useFakeTimers());
afterEach(() => jest.useRealTimers());

it('saves once typing pauses, with the version it edited, then the next version', async () => {
  const { a, calls } = adapter([]);
  await mount(a);

  edit('Pay');
  edit('Payment');
  expect(a.save).not.toHaveBeenCalled();
  await act(async () => {
    jest.advanceTimersByTime(800);
  });
  expect(calls).toEqual([{ title: 'Payment', version: 4 }]);

  edit('Payment reminder');
  await act(async () => {
    jest.advanceTimersByTime(800);
  });
  expect(calls[1]).toEqual({ title: 'Payment reminder', version: 5 });
  expect(screen.getByTestId('editor').dataset.save).toBe('saved');
});

it('moves "Last edited" to the save, with who made it', async () => {
  const by = { kind: 'person' as const, id: '9', name: 'Lina Haddad' };
  const { a } = adapter([{ ok: true, version: 5, updatedAt: '2026-11-08 09:30:00', updatedBy: by }]);
  await mount(a);

  edit('Payment');
  await act(async () => {
    jest.advanceTimersByTime(800);
  });

  const shown = lastProps.document as WhityDocument;
  expect(shown.updatedAt).toBe('2026-11-08 09:30:00');
  expect(shown.updatedBy).toEqual(by);
  expect(shown.title).toBe('Payment');
});

it('on a conflict, stops saving and offers the newer version', async () => {
  const { a } = adapter([{ ok: false, conflict: true, currentVersion: 9 }]);
  await mount(a);

  edit('Mine');
  await act(async () => {
    jest.advanceTimersByTime(800);
  });
  expect(screen.getByRole('alert').textContent).toContain('Someone else saved this document');
  expect(screen.getByRole('button', { name: 'Load the newer version' })).toBeTruthy();

  edit('Still mine');
  await act(async () => {
    jest.advanceTimersByTime(5000);
  });
  expect(a.save).toHaveBeenCalledTimes(1);
});

it('retries a failed save, later each time', async () => {
  const { a, calls } = adapter([new Error('network'), new Error('network')]);
  await mount(a);

  edit('Draft');
  await act(async () => {
    jest.advanceTimersByTime(800);
  });
  expect(screen.getByTestId('editor').dataset.save).toBe('error');

  await act(async () => {
    jest.advanceTimersByTime(2000);
  });
  expect(calls).toHaveLength(2);

  await act(async () => {
    jest.advanceTimersByTime(3999);
  });
  expect(calls).toHaveLength(2);
  await act(async () => {
    jest.advanceTimersByTime(1);
  });
  expect(calls).toHaveLength(3);
  expect(calls[2]).toEqual({ title: 'Draft', version: 4 });
  expect(screen.getByTestId('editor').dataset.save).toBe('saved');
});

describe('a title that is too long (WHIT-2315)', () => {
  const wait = (ms: number) =>
    act(async () => {
      jest.advanceTimersByTime(ms);
    });
  const problem = () => lastProps.titleProblem as { why: string; over: string } | null;
  const leaves = () => !window.dispatchEvent(new Event('beforeunload', { cancelable: true }));
  const long = 'ع'.repeat(300);
  const BODY = [{ id: 'new', type: 'paragraph', content: [{ type: 'text', text: 'Changed' }] }] as unknown as WhityDocument['blocks'];

  it('saves the rest without it, says so at the title, and saves the title by itself once it fits', async () => {
    const { a, calls } = adapter([]);
    await mount(a);

    act(() => lastOnChange?.({ ...SAMPLE_DOCUMENT, title: long, blocks: BODY }));
    await wait(800);
    expect(a.save).toHaveBeenCalledTimes(1);
    const patch = (a.save as jest.Mock).mock.calls[0][1];
    expect(patch).toHaveProperty('blocks', BODY);
    expect(patch).not.toHaveProperty('title');
    expect(problem()).toEqual({ why: expect.stringContaining('255'), over: 'Characters to remove: 45.' });
    expect(screen.getByTestId('editor').textContent).toBe(long);
    expect(leaves()).toBe(true);

    edit('ع'.repeat(255));
    await wait(800);
    expect(calls[1]).toEqual({ title: 'ع'.repeat(255), version: 5 });
    expect(problem()).toBeNull();
    expect(leaves()).toBe(false);
  });

  it.each([
    ['Arabic', 'ش'],
    ['emoji', '🎉'],
  ])('counts as the server does: %s', async (_name, one) => {
    const { a, calls } = adapter([]);
    await mount(a);

    edit(one.repeat(256));
    await wait(800);
    expect(calls[0].title).toBeUndefined();
    expect(problem()?.over).toBe('Characters to remove: 1.');

    edit(one.repeat(255));
    await wait(800);
    expect(calls[1].title).toBe(one.repeat(255));
  });

  it('has the limit the server has', () => {
    const php = readFileSync(join(__dirname, '../../src/Api/DocumentSourcesApiHandler.php'), 'utf8');
    expect(php).toContain(`MAX_TITLE = ${TITLE_MAX};`);
  });

  it('keeps it through a failed save and its retry', async () => {
    const { a, calls } = adapter([new Error('network')]);
    await mount(a);

    edit(long);
    await wait(800);
    expect(screen.getByTestId('editor').dataset.save).toBe('error');
    await wait(2000);
    expect(calls).toHaveLength(2);
    expect(calls[1].title).toBeUndefined();
    expect(screen.getByTestId('editor').textContent).toBe(long);
  });

  it('keeps it when the newer version is loaded after a conflict', async () => {
    const { a } = adapter([{ ok: false, conflict: true, currentVersion: 9 }]);
    await mount(a);

    edit(long);
    await wait(800);
    (a.load as jest.Mock).mockResolvedValue({ document: { ...SAMPLE_DOCUMENT, title: 'Theirs', blocks: BODY }, version: 9 });
    await act(async () => fireEvent.click(screen.getByRole('button', { name: 'Load the newer version' })));

    expect((lastProps.document as WhityDocument).blocks).toBe(BODY);
    expect(screen.getByTestId('editor').textContent).toBe(long);
    expect(problem()).not.toBeNull();
  });

  it('keeps it when somebody else changes the document', async () => {
    const { a } = adapter([]);
    a.loadCollab = jest.fn(async () => ({ suggestions: [], threads: [], cursor: null }));
    a.collabChanges = jest.fn(async () => ({ suggestions: [], threads: [], cursor: null, draftVersion: 20 })) as unknown as DocumentEditorAdapter['collabChanges'];
    await mount(a);

    edit(long);
    await wait(800);
    (a.load as jest.Mock).mockResolvedValue({ document: { ...SAMPLE_DOCUMENT, title: 'Theirs', blocks: BODY }, version: 20 });
    await wait(10000);

    expect((lastProps.document as WhityDocument).blocks).toBe(BODY);
    expect(screen.getByTestId('editor').textContent).toBe(long);
  });

  it('Back asks first, and doesn’t ask once all is saved', async () => {
    const { a } = adapter([]);
    const onBack = jest.fn();
    render(<DocumentEditorScreen id="7" adapter={a} canEdit onBack={onBack} />);
    await act(async () => {});
    const back = () => act(() => (lastProps.back as { onClick: () => void }).onClick());

    edit(long);
    await wait(800);
    back();
    expect(onBack).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'Keep editing' }));

    edit('Short');
    back();
    // What was waiting is sent on the way out.
    expect(a.save).toHaveBeenLastCalledWith('7', expect.objectContaining({ title: 'Short' }), 5);
    expect(onBack).toHaveBeenCalledTimes(1);
    await act(async () => {});
  });
});

it('says why the server refused a save, until one goes through', async () => {
  const { a } = adapter([{ ok: false, conflict: false, refused: 'This document isn’t here any more.' }]);
  await mount(a);

  edit('Draft');
  await act(async () => {
    jest.advanceTimersByTime(800);
  });
  expect(screen.getByRole('alert').textContent).toBe('Your latest changes aren’t saved. This document isn’t here any more.');
  expect(screen.getByTestId('editor').dataset.save).toBe('error');

  await act(async () => {
    jest.advanceTimersByTime(2000);
  });
  expect(screen.queryByRole('alert')).toBeNull();
  expect(screen.getByTestId('editor').dataset.save).toBe('saved');
});

it('loads the services of the rich blocks once and hands them to the editor (M3)', async () => {
  const { a } = adapter([]);
  const services = { recordTypes: [{ key: 'document', label: 'Issued document' }] };
  a.loadServices = jest.fn(async () => services);
  await mount(a);

  expect(a.loadServices).toHaveBeenCalledWith('7');
  expect(lastServices).toBe(services);
});

it('still opens the document when its services fail to load', async () => {
  const { a } = adapter([]);
  a.loadServices = jest.fn(async () => {
    throw new Error('offline');
  });
  await mount(a);

  expect(lastServices).toEqual({});
  expect(screen.getByTestId('editor').textContent).toBe(SAMPLE_DOCUMENT.title);
});

describe('templates (M4, the Document designer)', () => {
  const TEMPLATE: WhityDocument = { ...SAMPLE_DOCUMENT, kind: 'template', recordType: 'document', defaultView: 'page', publishedVersion: 2 };
  const SETUP = {
    fields: [
      { group: 'Document', items: [{ path: 'document.title', label: 'Document title' }, { path: 'document.number', label: 'Document number', required: true }] },
      { group: 'Today', items: [{ path: 'today', label: 'Today' }] },
    ],
    letterhead: { name: 'Example Bakery', lines: [] },
  };

  function templateAdapter() {
    const { a, calls } = adapter([]);
    a.load = jest.fn(async () => ({ document: TEMPLATE, version: 4 }));
    a.loadTemplate = jest.fn(async () => SETUP);
    a.publishCheck = jest.fn(async () => []);
    a.publish = jest.fn(async () => 3);
    a.preview = jest.fn(async () => ({ label: '#3 · Receipt', values: { 'document.title': 'Receipt' } }));
    return { a, calls };
  }

  it('hands the editor the fields, letterhead and the reference and date fields', async () => {
    const { a } = templateAdapter();
    await mount(a);

    expect(a.loadTemplate).toHaveBeenCalledWith('document');
    expect(lastProps.fields).toBe(SETUP.fields);
    expect(lastProps.letterhead).toBe(SETUP.letterhead);
    expect(lastProps.pageFields).toEqual({ reference: SETUP.fields[0].items[1], date: SETUP.fields[1].items[0] });
    expect((lastProps.publish as { publishedVersion: number }).publishedVersion).toBe(2);
  });

  it('previews a template with no record type with its fields’ examples, and says so (WHIT-1000)', async () => {
    const { a } = templateAdapter();
    const plain: WhityDocument = { ...TEMPLATE, recordType: undefined, ownFields: [{ key: 'slot', label: 'Delivery slot', sample: 'Tuesday' }] };
    a.load = jest.fn(async () => ({ document: plain, version: 4 }));
    a.loadTemplate = jest.fn(async () => ({
      ...SETUP,
      fields: [{ group: 'Today', items: [{ path: 'today', label: 'Today', sample: '7 November 2026' }] }],
    }));
    a.preview = jest.fn(async () => ({ label: '', values: { today: '8 November 2026', 'template.slot': null } }));
    await mount(a);

    await act(async () => {
      (lastProps.onPreview as () => void)();
    });
    const preview = lastProps.preview as { label: string; values: Record<string, string | null>; examples?: boolean };
    expect(a.preview).toHaveBeenCalledWith('7', null);
    expect(preview.examples).toBe(true);
    expect(preview.label).toBe('example values');
    // A value the server has wins over the example; an empty one takes it.
    expect(preview.values.today).toBe('8 November 2026');
    expect(preview.values['template.slot']).toBe('Tuesday');
  });

  it('saves what is waiting before publishing, then publishes that version', async () => {
    const { a, calls } = templateAdapter();
    await mount(a);

    act(() => lastOnChange?.({ ...TEMPLATE, title: 'Payment reminder' }));
    const publish = lastProps.publish as { publish: () => Promise<void> };
    await act(async () => {
      await publish.publish();
    });
    expect(calls).toEqual([{ title: 'Payment reminder', version: 4 }]);
    expect(a.publish).toHaveBeenCalledWith('7', 5);
    expect((lastProps.publish as { publishedVersion: number }).publishedVersion).toBe(3);
  });

  describe('the document theme (M4d, E.44)', () => {
    const THEME: ResolvedDocumentTheme = {
      ref: 'tenant.workspace',
      version: 2,
      hash: 'h1',
      tokens: { accent: '#B74C05', accentOnDark: '#F0A070', accentUse: 'title-and-headings', letterhead: { logo: 'wide', lines: ['phone', 'address', 'email'] } },
      sources: {},
      adjustments: [],
    };
    const THEMED_SETUP = {
      ...SETUP,
      letterhead: { name: 'Example Bakery', lines: ['Mecca Street 112, Amman', 'Tax no. 0123456'] },
      letterheadParts: { address: 'Mecca Street 112, Amman', taxId: 'Tax no. 0123456', phone: '+962 6 555 0101', email: null },
      logos: { wide: null, square: '/branding/square.png' },
    };

    it('hands the editor the theme tokens, and the letterhead the theme names from the parts', async () => {
      const { a } = templateAdapter();
      a.load = jest.fn(async () => ({ document: TEMPLATE, version: 4, resolvedTheme: THEME }));
      a.loadTemplate = jest.fn(async () => THEMED_SETUP);
      await mount(a);

      expect(lastProps.theme).toEqual(THEME.tokens);
      expect(lastProps).not.toHaveProperty('accent');
      // The theme's lines in its order; the email isn't set, so it's left out. Wide falls back to square.
      expect(lastProps.letterhead).toEqual({
        name: 'Example Bakery',
        lines: ['+962 6 555 0101', 'Mecca Street 112, Amman'],
        logo: '/branding/square.png',
        logoShape: 'square',
      });
    });

    it('takes the new theme from the save response', async () => {
      const { a } = templateAdapter();
      a.load = jest.fn(async () => ({ document: TEMPLATE, version: 4, resolvedTheme: THEME }));
      a.loadTemplate = jest.fn(async () => THEMED_SETUP);
      const next: ResolvedDocumentTheme = { ...THEME, hash: 'h2', tokens: { ...THEME.tokens, accent: '#0961BB', accentUse: 'title', letterhead: { logo: 'none', lines: ['taxId'] } } };
      a.save = jest.fn(async () => ({ ok: true as const, version: 5, updatedAt: 'now', resolvedTheme: next }));
      await mount(a);

      act(() => lastOnChange?.({ ...TEMPLATE, title: 'Payment reminder' }));
      await act(async () => {
        jest.advanceTimersByTime(800);
      });
      expect(a.save).toHaveBeenCalled();
      expect(lastProps.theme).toEqual(next.tokens);
      expect(lastProps.letterhead).toEqual({ name: 'Example Bakery', lines: ['Tax no. 0123456'], logo: null, logoShape: 'none' });
    });

    it('a save without a theme keeps the one it has', async () => {
      const { a } = templateAdapter();
      a.load = jest.fn(async () => ({ document: TEMPLATE, version: 4, resolvedTheme: THEME }));
      await mount(a);

      act(() => lastOnChange?.({ ...TEMPLATE, title: 'Payment reminder' }));
      await act(async () => {
        jest.advanceTimersByTime(800);
      });
      expect(a.save).toHaveBeenCalled();
      expect(lastProps.theme).toEqual(THEME.tokens);
    });

    it('without a theme the letterhead is the default one', async () => {
      const { a } = templateAdapter();
      a.loadTemplate = jest.fn(async () => THEMED_SETUP);
      await mount(a);

      expect(lastProps.theme).toBeNull();
      expect(lastProps.letterhead).toBe(THEMED_SETUP.letterhead);
    });
  });

  it('a note has no fields or Publish', async () => {
    const { a } = templateAdapter();
    a.load = jest.fn(async () => ({ document: SAMPLE_DOCUMENT, version: 4 }));
    await mount(a);

    expect(a.loadTemplate).not.toHaveBeenCalled();
    expect(lastProps.publish).toBeUndefined();
    expect(lastProps.fields).toBeUndefined();
  });
});

describe('issuing mode (M4c)', () => {
  const TEMPLATE: WhityDocument = {
    ...SAMPLE_DOCUMENT,
    kind: 'template',
    title: 'Draft title',
    recordType: 'invoice',
    defaultView: 'page',
    publishedVersion: 2,
    ownFields: [{ key: 'draftonly', label: 'Draft only' }],
  };
  const LETTER: WhityDocument = {
    ...SAMPLE_DOCUMENT,
    kind: 'letter',
    title: 'Example Bakery invoice',
    recordType: 'invoice',
    defaultView: 'page',
    ownFields: [{ key: 'slot', label: 'Delivery slot', sample: 'Tuesday' }],
  };
  const SETUP = {
    fields: [{ group: 'Invoice', items: [{ path: 'invoice.number', label: 'Invoice number', required: true }] }],
    letterhead: { name: 'Example Bakery', lines: [] },
  };

  function issueAdapter(document: WhityDocument) {
    const { a, calls } = adapter([]);
    a.load = jest.fn(async () => ({ document, version: 4 }));
    a.loadTemplate = jest.fn(async () => SETUP);
    a.publishCheck = jest.fn(async () => []);
    a.publish = jest.fn(async () => 3);
    a.findRecords = jest.fn(async () => [{ ref: 'invoice:32', label: 'INV-032 · Example Café' }]);
    a.preview = jest.fn(async (_id: string, record: string | null) => ({
      label: record === 'invoice:31' ? 'INV-031 · Example Bakery' : 'INV-032 · Example Café',
      values: { 'invoice.number': record === 'invoice:31' ? 'INV-031' : 'INV-032' },
    }));
    // The published version differs from the draft: that is what must show.
    a.loadVersion = jest.fn(async () => ({
      title: 'Example Bakery invoice',
      blocks: SAMPLE_DOCUMENT.blocks,
      ownFields: [{ key: 'slot', label: 'Delivery slot', sample: 'Tuesday' }],
    }));
    a.copyForIssue = jest.fn(async () => '12');
    a.issue = jest.fn(async () => ({ ok: true as const, documentId: 88 }));
    return { a, calls };
  }

  async function mountIssue(a: DocumentEditorAdapter, record: string | null = 'invoice:31') {
    const onIssued = jest.fn();
    const onEditCopy = jest.fn();
    render(<DocumentEditorScreen id="7" adapter={a} canEdit issue={{ record, onIssued, onEditCopy }} />);
    await act(async () => {});
    return { onIssued, onEditCopy };
  }

  it('on a template shows the published version, read-only, previewed with the record, without Publish', async () => {
    const { a } = issueAdapter(TEMPLATE);
    await mountIssue(a);

    expect(a.loadVersion).toHaveBeenCalledWith('7', 2);
    expect(screen.getByTestId('editor').textContent).toBe('Example Bakery invoice');
    expect(lastProps.canEdit).toBe(false);
    expect(lastProps.publish).toBeUndefined();
    expect(lastProps.editWhilePreviewing).toBe(false);
    expect(a.preview).toHaveBeenCalledWith('7', 'invoice:31');
    expect((lastProps.preview as { label: string }).label).toBe('INV-031 · Example Bakery');
    expect(screen.getByTestId('issue-record').textContent).toBe('INV-031 · Example Bakery');
    // The published version's own fields, not the draft's.
    expect(screen.getByText('Delivery slot')).toBeTruthy();
    expect(screen.queryByText('Draft only')).toBeNull();

    // Nothing is saved, whatever the editor reports.
    act(() => lastOnChange?.({ ...TEMPLATE, title: 'Changed' }));
    await act(async () => {
      jest.advanceTimersByTime(2000);
    });
    expect(a.save).not.toHaveBeenCalled();
  });

  it('on a template prints with the theme frozen in the published version, not the draft’s', async () => {
    const draft: ResolvedDocumentTheme = {
      ref: 'tenant.autumn',
      version: 3,
      hash: 'draft',
      tokens: { accent: '#0961BB', accentOnDark: '#7FB2F0', accentUse: 'title', letterhead: { logo: 'square', lines: ['address'] } },
      sources: {},
      adjustments: [],
    };
    const frozen: ResolvedDocumentTheme = { ...draft, ref: 'tenant.workspace', hash: 'frozen', tokens: { ...draft.tokens, accent: '#B74C05' } };
    const { a } = issueAdapter(TEMPLATE);
    a.load = jest.fn(async () => ({ document: TEMPLATE, version: 4, resolvedTheme: draft }));
    const version = a.loadVersion!;
    a.loadVersion = jest.fn(async (id: string, v: number) => ({ ...(await version(id, v)), resolvedTheme: frozen }));
    await mountIssue(a);

    expect(lastProps.theme).toEqual(frozen.tokens);
  });

  it('says how many of its own fields are filled, and hides the formatting toolbar (WHIT-1000)', async () => {
    const { a } = issueAdapter(TEMPLATE);
    await mountIssue(a);

    expect(lastProps.hideToolbar).toBe(true);
    expect(screen.getByTestId('issue-filled').textContent).toBe('0 of 1 filled');
    fireEvent.change(screen.getByLabelText('Delivery slot'), { target: { value: 'Tuesday' } });
    expect(screen.getByTestId('issue-filled').textContent).toBe('1 of 1 filled');
  });

  it('issues for the record with the own fields typed, which also show in the preview, then goes to the document', async () => {
    const { a } = issueAdapter(TEMPLATE);
    const { onIssued } = await mountIssue(a);

    fireEvent.change(screen.getByLabelText('Delivery slot'), { target: { value: ' Tuesday 9:00 ' } });
    expect((lastProps.preview as { values: Record<string, string> }).values['template.slot']).toBe('Tuesday 9:00');

    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Issue' }));
    });
    expect(a.issue).toHaveBeenCalledWith('7', { record: 'invoice:31', values: { slot: 'Tuesday 9:00' } });
    expect(onIssued).toHaveBeenCalledWith(88);
  });

  it('shows the refusal plainly, naming own fields by their label', async () => {
    const { a } = issueAdapter(TEMPLATE);
    a.issue = jest.fn(async () => ({
      ok: false as const,
      message: 'Some required fields have no value',
      missing: ['template.slot', 'invoice.number'],
    }));
    const { onIssued } = await mountIssue(a);

    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Issue' }));
    });
    const alert = screen.getByRole('alert');
    expect(alert.textContent).toContain('Some required fields have no value');
    expect(alert.textContent).toContain('Some required fields have no value. Needs a value: Delivery slot, Invoice number.');
    expect(onIssued).not.toHaveBeenCalled();
  });

  it('asks for the record when the template needs one and none was given, and cannot issue until then', async () => {
    const { a } = issueAdapter(TEMPLATE);
    await mountIssue(a, null);

    expect(screen.getByRole('dialog')).toBeTruthy();
    expect((screen.getByRole('button', { name: 'Issue', hidden: true }) as HTMLButtonElement).disabled).toBe(true);
    expect(a.preview).not.toHaveBeenCalled();
  });

  it('Edit before issuing copies the published version and opens the copy with the same record', async () => {
    const { a } = issueAdapter(TEMPLATE);
    const { onEditCopy } = await mountIssue(a);

    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Edit before issuing' }));
    });
    expect(a.copyForIssue).toHaveBeenCalledWith('7');
    expect(onEditCopy).toHaveBeenCalledWith('12', 'invoice:31');
  });

  it('a template never published cannot be issued, and says why', async () => {
    const { a } = issueAdapter({ ...TEMPLATE, publishedVersion: undefined });
    await mountIssue(a);

    expect(a.loadVersion).not.toHaveBeenCalled();
    expect(screen.getByText(/been published, so no document/)).toBeTruthy();
    expect((screen.getByRole('button', { name: 'Issue' }) as HTMLButtonElement).disabled).toBe(true);
    expect(screen.queryByRole('button', { name: 'Edit before issuing' })).toBeNull();
  });

  it('on a letter edits and autosaves with the preview on, and saves the draft before issuing it', async () => {
    const { a, calls } = issueAdapter(LETTER);
    await mountIssue(a);

    expect(a.loadVersion).not.toHaveBeenCalled();
    expect(lastProps.canEdit).toBe(true);
    expect(lastProps.editWhilePreviewing).toBe(true);
    expect(lastProps.onClosePreview).toBeUndefined();
    expect(screen.queryByRole('button', { name: 'Edit before issuing' })).toBeNull();

    act(() => lastOnChange?.({ ...LETTER, title: 'Example Bakery invoice, kitchen' }));
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Issue' }));
    });
    expect(calls).toEqual([{ title: 'Example Bakery invoice, kitchen', version: 4 }]);
    expect(a.issue).toHaveBeenCalledWith('7', { record: 'invoice:31', values: {} });
  });
});

describe('comments and suggestions (M5)', () => {
  const open = (id: string, status = 'open') => ({
    id,
    by: { kind: 'person' as const, id: '11', name: 'Rana' },
    at: '2026-10-29T13:52:00Z',
    kind: 'text' as const,
    summary: 'Delete',
    status: status as 'open',
    patch: { op: 'delete-blocks' as const, blockIds: ['b1'] },
  });

  it('a stale decision refreshes the rail and the draft instead of failing', async () => {
    const { a } = adapter([]);
    a.loadCollab = jest
      .fn()
      .mockResolvedValueOnce({ suggestions: [open('41'), open('42')], threads: [], cursor: 'c1' })
      .mockResolvedValueOnce({ suggestions: [open('42')], threads: [], cursor: 'c2' });
    a.decide = jest.fn(async () => ({ ok: false as const, reason: 'stale' as const }));
    render(<DocumentEditorScreen id="7" adapter={a} canEdit />);
    await act(async () => {});
    const collab = () => lastProps.collab as { suggestions: { id: string }[]; onDecide: (id: string, d: string) => Promise<void> };
    expect(collab().suggestions.map((s) => s.id)).toEqual(['41', '42']);
    await act(async () => {
      await collab().onDecide('41', 'accepted');
    });
    expect(a.loadCollab).toHaveBeenCalledTimes(2);
    expect(a.load).toHaveBeenCalledTimes(2);
    expect(collab().suggestions.map((s) => s.id)).toEqual(['42']);
  });

  it('a suggestion that turned stale or was decided elsewhere leaves the rail when polled', async () => {
    const { a } = adapter([]);
    a.loadCollab = jest.fn(async () => ({ suggestions: [open('41'), open('42')], threads: [], cursor: 'c1' }));
    a.collabChanges = jest.fn(async () => ({ cursor: 'c2', draftVersion: 4, suggestions: [open('41', 'stale'), open('43')], threads: [] }));
    render(<DocumentEditorScreen id="7" adapter={a} canEdit />);
    await act(async () => {});
    await act(async () => {
      jest.advanceTimersByTime(10000);
    });
    const ids = (lastProps.collab as { suggestions: { id: string }[] }).suggestions.map((s) => s.id);
    expect(ids).toEqual(['42', '43']);
  });
});
