/**
 * A form testing the guided way (WHIT-1707): the version the server gave opens, the
 * switch is on both, switching keeps the place and the answers, and what is reported
 * is time and place only. Example Bakery's supplier form, invented answers.
 */

import React, { useState } from 'react';
import { act, render, renderHook, screen, waitFor } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import type { Answer } from '@/components/forms/form-fields';
import { FormFill, type FillableField, type FormSectionSpec } from '@/components/forms/form-fill';
import { IDLE_AFTER_MS, useGuidedTest, type FormVersion, type GuidedReport } from '@/components/forms/use-guided-test';

jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'ltr' }) }));

function field(key: string, label: string, position: number, required = false): FillableField {
  return {
    field_key: key, field_type: 'text', label: { en: label }, help_text: null, is_required: required,
    options: [], multi_valued: false, position, visible_when: null,
  };
}

const FIELDS = [field('supplier', 'Supplier', 1), field('city', 'City', 2), field('crates', 'Crates', 3), field('flour', 'Flour', 4)];
const SECTIONS: FormSectionSpec[] = [
  { key: 'about', field_keys: ['supplier', 'city'], title: { en: 'About' } },
  { key: 'goods', field_keys: ['crates', 'flour'], title: { en: 'Goods' } },
];

function Harness({
  version, initialStep, initial = {}, resuming, onVersionChange, onPlaceChange,
}: {
  version?: FormVersion;
  initialStep?: number;
  initial?: Record<string, Answer>;
  resuming?: boolean;
  onVersionChange?: (version: FormVersion) => void;
  onPlaceChange?: (section: string | null, review: boolean) => void;
}) {
  const [answers, setAnswers] = useState<Record<string, Answer>>(initial);

  return (
    <FormFill
      fields={FIELDS}
      sections={SECTIONS}
      answers={answers}
      onAnswersChange={setAnswers}
      preferArabic={false}
      submitLabel="Send"
      submit={jest.fn()}
      guidedAvailable
      version={version}
      initialStep={initialStep}
      resuming={resuming}
      onVersionChange={onVersionChange}
      onPlaceChange={onPlaceChange}
    />
  );
}

const heading = () => screen.getByTestId('guided-heading').textContent;
const button = (name: string) => screen.getByRole('button', { name });

describe('the two versions of a form', () => {
  beforeEach(() => window.localStorage.clear());

  it('opens the version the server gave, whatever this browser remembers', () => {
    window.localStorage.setItem('whity:forms:guided', '1');
    const { unmount } = render(<Harness version="normal" />);
    expect(screen.queryByTestId('guided-fill')).toBeNull();
    unmount();

    window.localStorage.clear();
    render(<Harness version="guided" />);
    expect(screen.getByTestId('guided-fill')).toBeTruthy();
    expect(screen.getByText('Beta')).toBeTruthy();
  });

  it('switches both ways without losing the answers or the step', async () => {
    const onVersionChange = jest.fn();
    render(<Harness version="normal" onVersionChange={onVersionChange} />);
    await userEvent.type(screen.getByLabelText(/Supplier/), 'Example Mill');
    await userEvent.click(button('Continue'));
    // The heading takes focus a frame later; typing before that would lose the letters.
    await waitFor(() => expect(document.activeElement).toBe(screen.getByTestId('step-heading')));
    await userEvent.type(screen.getByLabelText(/Crates/), '12');

    await userEvent.click(button('Try the guided way (beta)'));
    // The first question still to answer on that step, with focus on it.
    expect(heading()).toBe('Flour');
    expect(document.activeElement).toBe(screen.getByTestId('guided-heading'));

    await userEvent.click(button('Switch to the normal form'));
    expect(screen.getByTestId('step-heading').textContent).toBe('Goods');
    expect((screen.getByLabelText(/Crates/) as HTMLInputElement).value).toBe('12');
    expect(onVersionChange.mock.calls).toEqual([['guided'], ['normal']]);
  });

  it('goes from checking the answers to checking the answers', async () => {
    render(<Harness version="normal" initialStep={2} resuming />);
    expect(screen.getByTestId('step-heading').textContent).toBe('Review');

    await userEvent.click(button('Try the guided way (beta)'));
    expect(heading()).toBe('Check your answers');
    await userEvent.click(button('Switch to the normal form'));
    expect(screen.getByTestId('step-heading').textContent).toBe('Review');
  });

  it('opens where they left off, and at the first question on a fresh start', () => {
    const { unmount } = render(<Harness version="guided" initialStep={1} resuming initial={{ supplier: 'Mill', crates: '12' }} />);
    expect(heading()).toBe('Flour');
    unmount();

    // Filled in for them, so they still get to see it.
    render(<Harness version="guided" initial={{ supplier: 'Example Mill' }} />);
    expect(heading()).toBe('Supplier');
  });

  it('says where they are in both versions, by section', async () => {
    const onPlaceChange = jest.fn();
    render(<Harness version="guided" initialStep={1} resuming onPlaceChange={onPlaceChange} />);
    await userEvent.click(button('Next'));
    await userEvent.click(button('Next'));
    expect(onPlaceChange.mock.calls).toEqual([['goods', false], [null, true]]);

    await userEvent.click(button('Switch to the normal form'));
    expect(screen.getByTestId('step-heading').textContent).toBe('Review');
    await userEvent.click(button('Back'));
    expect(onPlaceChange).toHaveBeenLastCalledWith('goods', false);
  });
});

describe('what a page reports', () => {
  beforeEach(() => jest.useFakeTimers());
  afterEach(() => {
    jest.useRealTimers();
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'visible' });
  });

  async function started(answer: FormVersion | null = 'guided') {
    const sent: GuidedReport[] = [];
    const send = jest.fn(async (report: GuidedReport) => {
      sent.push(report);

      return answer;
    });
    const view = renderHook(() => useGuidedTest(send));
    await act(async () => {
      await view.result.current.ask();
    });
    act(() => view.result.current.placed('about', false));

    return { sent, send, view };
  }
  const wait = (ms: number) => act(async () => void (await jest.advanceTimersByTimeAsync(ms)));
  const seconds = (sent: GuidedReport[]) => sent.reduce((sum, report) => sum + (report.active_seconds ?? 0), 0);

  it('counts time in use, and leaves out an idle stretch', async () => {
    const { sent, view } = await started();
    expect(view.result.current.version).toBe('guided');

    // Not `wait`: that lets the page breathe every tick, and there are hundreds.
    act(() => void jest.advanceTimersByTime(IDLE_AFTER_MS + 600_000));
    await wait(0);
    window.dispatchEvent(new Event('keydown'));
    await wait(10_000);
    await act(async () => view.result.current.beforeSubmit());

    expect(seconds(sent)).toBeGreaterThan(IDLE_AFTER_MS / 1000 + 5);
    expect(seconds(sent)).toBeLessThan(IDLE_AFTER_MS / 1000 + 13);
  });

  it('stops counting while the page is out of sight', async () => {
    const { sent, send, view } = await started();
    await wait(20_000);
    Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'hidden' });
    await act(async () => void document.dispatchEvent(new Event('visibilitychange')));
    expect(send).toHaveBeenLastCalledWith(expect.objectContaining({ active_seconds: 20 }), true);

    for (let i = 0; i < 5; i++) {
      window.dispatchEvent(new Event('pointermove'));
      await wait(30_000);
    }
    await act(async () => view.result.current.beforeSubmit());
    expect(seconds(sent)).toBe(20);
  });

  it('keeps time it could not send, and sends no answer', async () => {
    const { sent, send, view } = await started();
    send.mockRejectedValueOnce(new Error('offline'));
    await wait(30_000);
    act(() => view.result.current.answered());
    await wait(0);
    await act(async () => view.result.current.switched('normal'));

    expect(sent[sent.length - 1]).toEqual({ version: 'normal', section: 'about', review: false, active_seconds: 30, started: true });
  });

  it('is the normal form, unmeasured, when the server cannot say', async () => {
    const send = jest.fn().mockRejectedValue(new Error('offline'));
    const { result } = renderHook(() => useGuidedTest(send));
    await act(async () => {
      expect(await result.current.ask()).toBe('normal');
    });
    act(() => result.current.answered());
    await wait(120_000);

    expect(send).toHaveBeenCalledTimes(1);
  });

  it('does not wait long for the server', async () => {
    const { result } = renderHook(() => useGuidedTest(() => new Promise(() => undefined)));
    let version: FormVersion | null = null;
    act(() => void result.current.ask().then((given) => (version = given)));
    await wait(5000);

    expect(version).toBe('normal');
  });
});
