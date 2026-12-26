/**
 * Printing a document on a workspace printer (WHIT-2155).
 *
 * What would go wrong unnoticed: a lost answer printing twice, the browser's
 * own print window going away for people without a printer, and saying
 * "printed" when only "sent" is known.
 */

import React, { act } from 'react';
import userEvent from '@testing-library/user-event';
import { render, screen, waitFor } from '@testing-library/react';

jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, fallback: string, params: Record<string, unknown> = {}) =>
    Object.entries(params).reduce((text, [name, value]) => text.replace(`{${name}}`, String(value)), fallback);
  return { useTranslation: () => t, useLanguageCode: () => 'en', useLanguageDirection: () => 'ltr' };
});
const mockApiFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({ apiFetch: (...args: unknown[]) => mockApiFetch(...args) }));

import { PrintSheet, printersForDocuments, type UsablePrinter } from '@/components/print-sheet';

const PRINTERS: UsablePrinter[] = [
  { id: 3, name: 'Office', kind: 'document', online: false, max_copies: 5 },
  { id: 4, name: 'Counter', kind: 'receipt', online: true, max_copies: 10 },
];
const job = (state: string, reason: string | null = null) => ({ id: 8, printer_id: 4, printer: 'Counter', computer: 'PC', kind: 'receipt', copies: 1, state, reason, created_at: '', ended_at: null });
const answer = (status: number, body: unknown) => Promise.resolve({ ok: status < 300, status, json: () => Promise.resolve(body) });
const bodies = () => mockApiFetch.mock.calls.filter(([p]) => p === '/api/v1/documents/7/print').map(([, init]) => JSON.parse((init as { body: string }).body) as Record<string, unknown>);
const browser = jest.fn();
const open = async () => act(async () => void render(<PrintSheet documentId={7} title="RCT-0207" printers={PRINTERS} onClose={jest.fn()} onBrowserPrint={browser} />));

beforeAll(() => {
  let made = 0;
  Object.defineProperty(globalThis.crypto, 'randomUUID', { configurable: true, value: () => `key-number-${(made += 1)}` });
  window.matchMedia = jest.fn().mockReturnValue({ matches: false, addEventListener: jest.fn(), removeEventListener: jest.fn() });
});
beforeEach(() => mockApiFetch.mockReset());

it('starts on a printer that is there, and says "sent", not "printed"', async () => {
  mockApiFetch.mockReturnValueOnce(answer(201, { data: job('waiting') })).mockReturnValue(answer(200, { data: job('sent') }));
  await open();
  expect(screen.getByTestId('print-printer-4')).toBeChecked();
  await userEvent.click(screen.getByTestId('print-send'));
  expect(bodies()[0]).toMatchObject({ printer_id: 4, copies: 1 });
  expect(screen.getByTestId('print-state')).toHaveTextContent('Waiting for the computer');
  await waitFor(() => expect(screen.getByTestId('print-state')).toHaveTextContent('Sent to the printer'), { timeout: 4000 });
});

it('uses the same key after a lost answer, and a new one for another print', async () => {
  mockApiFetch.mockRejectedValueOnce(new Error('offline')).mockReturnValue(answer(201, { data: job('unknown') }));
  await open();
  await userEvent.click(screen.getByTestId('print-send'));
  expect(screen.getByText('It wasn’t sent. Try again.')).toBeInTheDocument();
  await userEvent.click(screen.getByTestId('print-send'));
  expect(screen.getByTestId('print-state')).toHaveTextContent('May have printed. Check the printer.');
  await userEvent.click(screen.getByText('Print again'));
  await userEvent.click(screen.getByTestId('print-send'));
  const keys = bodies().map((b) => b.key);
  expect(keys[1]).toBe(keys[0]);
  expect(keys[2]).not.toBe(keys[0]);
});

it('says what to do about a refusal, keeps to the most copies, and offers the browser', async () => {
  mockApiFetch.mockReturnValue(answer(422, { error: 'x', details: { code: 'not_a_receipt' } }));
  await open();
  await userEvent.click(screen.getByTestId('print-send'));
  expect(screen.getByText('This document is wider than a receipt. Choose an office printer.')).toBeInTheDocument();
  await userEvent.clear(screen.getByTestId('print-copies'));
  await userEvent.type(screen.getByTestId('print-copies'), '11');
  expect(screen.getByTestId('print-send')).toBeDisabled();
  await userEvent.click(screen.getByText('Use another printer…'));
  expect(browser).toHaveBeenCalled();
});

it('finds no printer when it can’t ask, and never offers one for labels', async () => {
  mockApiFetch.mockReturnValueOnce(answer(403, {}));
  expect(await printersForDocuments()).toEqual([]);
  mockApiFetch.mockReturnValueOnce(answer(200, { data: [...PRINTERS, { ...PRINTERS[0], id: 5, kind: 'label' }] }));
  expect((await printersForDocuments()).map((p) => p.id)).toEqual([3, 4]);
});
