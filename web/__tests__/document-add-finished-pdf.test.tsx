import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

/**
 * "Add a finished PDF" on a document's page (WHIT-1610): choosing a file asks
 * first, sends the file itself, and says why when the server refuses.
 */

const apiFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: {}, apiFetch: (...args: unknown[]) => apiFetch(...args) }));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ has: () => true }) }));
jest.mock('@/components/chat/discuss-in-chat', () => ({ DiscussInChat: () => null, recordLink: () => '' }));

import { DocumentHeaderActions } from '@/app/(protected)/admin/document-library/[id]/header-actions';
import type { DocumentRecord } from '@/app/(protected)/admin/document-library/[id]/types';

const record = { id: 5, title: 'Profile', artifacts: [], withdrawn_at: null } as unknown as DocumentRecord;
const pdf = new File(['%PDF-1.7'], 'profile.pdf', { type: 'application/pdf' });

function choose(onFileAdded = jest.fn()) {
  render(<DocumentHeaderActions record={record} onWithdrawn={jest.fn()} onFileAdded={onFileAdded} />);
  fireEvent.change(screen.getByTestId('document-finished-pdf'), { target: { files: [pdf] } });
  return onFileAdded;
}

beforeEach(() => jest.clearAllMocks());

it('asks first, then sends the chosen file and reloads the record', async () => {
  apiFetch.mockResolvedValue({ ok: true, status: 201 });
  const onFileAdded = choose();

  expect(await screen.findByText('Add profile.pdf?')).toBeInTheDocument();
  expect(apiFetch).not.toHaveBeenCalled();

  fireEvent.click(screen.getByRole('button', { name: 'Add PDF' }));
  await waitFor(() => expect(onFileAdded).toHaveBeenCalledTimes(1));
  const [url, init] = apiFetch.mock.calls[0] as [string, RequestInit];
  expect(url).toBe('/api/v1/documents/5/files');
  expect(init.method).toBe('POST');
  expect((init.body as FormData).get('file')).toBe(pdf);
});

it.each([
  ['signed', 'This document is signed, so its file cannot be changed.'],
  ['reviewed', 'This document is in review or already approved, so its file cannot be changed.'],
])('says why when the document is %s, and changes nothing', async (code, why) => {
  apiFetch.mockResolvedValue({ ok: false, status: 409, json: async () => ({ details: { code } }) });
  const onFileAdded = choose();

  fireEvent.click(await screen.findByRole('button', { name: 'Add PDF' }));
  await waitFor(() => expect(addToast).toHaveBeenCalledWith(why, 'error'));
  expect(onFileAdded).not.toHaveBeenCalled();
});
