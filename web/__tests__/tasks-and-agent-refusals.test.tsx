/** #3480: why Taskaat or an agent check refused, in the reader's language. */
import { renderHook } from '@testing-library/react';
import { useAgentRefusal } from '@/components/agents/use-agent-refusal';
import { useTasksResult } from '@/components/tasks/use-tasks-refusal';

let language = 'ar';
jest.mock('@whity/features/i18n', () => ({
  useTranslation: () => (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`,
  useLanguageCode: () => language,
}));

const refusedWith = (error: { error: string; details?: unknown }) => ({ error, response: { status: 502 } as Response });

it('words a Taskaat refusal by its code, and keeps the status the screens read', () => {
  language = 'ar';
  const { result } = renderHook(() => useTasksResult());
  const read = (error: { error: string; details?: unknown }) => {
    try {
      return result.current(refusedWith(error), 'Fallback');
    } catch (thrown) {
      return thrown;
    }
  };
  expect(read({ error: 'Taskaat is not answering.', details: { code: 'taskaat_not_answering' } })).toMatchObject({
    message: '«Taskaat isn’t answering. Try again in a minute.»',
    status: 502,
    code: 'taskaat_not_answering',
  });
  expect(read({ error: 'English only', details: { code: 'task_duplicate', existing_task: 'BAKE-7' } })).toMatchObject({ message: expect.stringContaining('BAKE-7') });
  // A reason Taskaat wrote itself has no code, so it shows as it came.
  expect(read({ error: 'Attach the evidence first.' })).toMatchObject({ message: 'Attach the evidence first.', code: null });
});

it('names the field that is too long, and leaves English readers the whole list', () => {
  const answer = {
    error: 'Invalid agent',
    errors: ['name must be at most 80 characters', 'name is required'],
    details: { code: 'agent_too_long', field: 'name', max: 80 },
  };
  language = 'ar';
  expect(renderHook(() => useAgentRefusal()).result.current(answer, 'Fallback')).toBe('««Role name» is too long. The most is 80 characters.»');
  language = 'en';
  expect(renderHook(() => useAgentRefusal()).result.current(answer, 'Fallback')).toBe(answer.errors.join('\n'));
});
