'use client';

/**
 * One question of a template (WHIT-1488, design section 44 §12 P6): what it
 * asks, whether it takes one answer or several, and what each answer adds to
 * the proposal or takes out of it.
 */

import { useState } from 'react';
import { BilingualField } from '@/components/proposals/bits';
import { FormDialog } from '@/components/proposals/catalog-dialogs';
import { useLocalName } from '@/components/crm/deal-bits';
import { UserText } from '@/components/ui/user-text';
import { filled, shownVersion, type Bilingual, type ProposalCatalog, type ProposalTemplate } from '@/lib/proposals/api';
import { QUESTION_SCENES } from '@/lib/proposals/question-scenes';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { Icon } from '@whity/ui/icon';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useTranslation } from '@whity/features/i18n';

export type TemplateQuestion = ProposalTemplate['questions'][number];
type TemplateAnswer = TemplateQuestion['answers'][number];

const MAX_ANSWERS = 12;
const NO_SCENE = '__none';

interface AnswerForm {
  id: number;
  key?: string;
  text: Bilingual;
  hint: Bilingual;
  add: string[];
  remove: string[];
}

/** An option's name in the reader's language, by its key. */
export function useOptionName(catalog: ProposalCatalog): (key: string) => string {
  const name = useLocalName();
  return (key) => {
    const option = (catalog.options ?? []).find((o) => o.key === key);
    return name(((option && shownVersion(option)?.names) ?? {}) as Record<string, string>, key);
  };
}

export function QuestionDialog({
  catalog,
  question,
  onClose,
  onSave,
  onRemove,
}: {
  catalog: ProposalCatalog;
  question?: TemplateQuestion;
  onClose: () => void;
  /** Saves it; a problem is thrown. */
  onSave: (question: TemplateQuestion) => Promise<void>;
  onRemove?: () => Promise<void>;
}) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const [text, setText] = useState<Bilingual>({ ...(question?.text as Bilingual | undefined) });
  const [hint, setHint] = useState<Bilingual>({ ...(question?.hint as Bilingual | undefined) });
  const [kind, setKind] = useState(question?.kind ?? 'one');
  const [required, setRequired] = useState(question?.required ?? true);
  const [scene, setScene] = useState(question?.animation ?? null);
  const [answers, setAnswers] = useState<AnswerForm[]>(() =>
    question
      ? question.answers.map((a, id) => ({ id, key: a.key, text: { ...(a.text as Bilingual) }, hint: { ...(a.hint as Bilingual | undefined) }, add: a.add ?? [], remove: a.remove ?? [] }))
      : [0, 1].map((id) => ({ id, text: {}, hint: {}, add: [], remove: [] }))
  );
  const change = (id: number, next: Partial<AnswerForm>) => setAnswers((all) => all.map((a) => (a.id === id ? { ...a, ...next } : a)));

  const save = async () => {
    const asked = filled(text);
    if (!asked.en && !asked.ar) return t('proposals.question.needText', 'Write the question.');
    const given: TemplateAnswer[] = [];
    for (const a of answers) {
      const words = filled(a.text);
      if (!words.en && !words.ar) return t('proposals.question.needAnswer', 'Write every answer, or remove the empty ones.');
      given.push({ ...(a.key ? { key: a.key } : {}), text: words, hint: filled(a.hint), add: a.add, remove: a.remove });
    }
    if (given.length === 0) return t('proposals.question.needAnswers', 'Give it at least one answer.');
    await onSave({ ...(question?.key ? { key: question.key } : {}), text: asked, hint: filled(hint), kind, required, animation: scene, answers: given });
    return null;
  };

  return (
    <FormDialog
      wide
      testId="question-dialog"
      title={question ? t('proposals.question.change', 'Change the question') : t('proposals.question.new', 'New question')}
      saveLabel={question ? t('action.save', 'Save') : t('proposals.question.add', 'Add the question')}
      other={
        onRemove && {
          label: t('proposals.question.remove', 'Remove'),
          run: async () => {
            await onRemove();
            return null;
          },
        }
      }
      onClose={onClose}
      onSave={save}
    >
      <BilingualField id="question-text" label={t('proposals.question.text', 'What it asks')} value={text} maxLength={200} onChange={setText} />
      <BilingualField id="question-hint" label={t('proposals.question.hint', 'A line of help, if it needs one')} value={hint} maxLength={500} onChange={setHint} />
      <div className="space-y-1.5">
        <label htmlFor="question-kind" className="text-xs font-semibold">
          {t('proposals.question.kind', 'It takes')}
        </label>
        <Select value={kind} onValueChange={(v) => setKind(v as 'one' | 'several')}>
          <SelectTrigger id="question-kind" className="w-full sm:w-72">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="one">{t('proposals.question.one', 'One answer')}</SelectItem>
            <SelectItem value="several">{t('proposals.question.several', 'Several answers')}</SelectItem>
          </SelectContent>
        </Select>
      </div>
      <label className="flex min-h-10 items-center gap-2 text-sm">
        <Checkbox checked={required} onCheckedChange={(v) => setRequired(v === true)} />
        {t('proposals.question.required', 'It needs an answer')}
      </label>
      {QUESTION_SCENES.length > 0 && (
        <div className="space-y-1.5">
          <label htmlFor="question-scene" className="text-xs font-semibold">
            {t('proposals.question.animation', 'Animation')}
          </label>
          <Select value={scene ?? NO_SCENE} onValueChange={(v) => setScene(v === NO_SCENE ? null : v)}>
            <SelectTrigger id="question-scene" className="w-full sm:w-72">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value={NO_SCENE}>{t('proposals.question.noAnimation', 'None')}</SelectItem>
              {QUESTION_SCENES.map((s) => (
                <SelectItem key={s.key} value={s.key}>
                  {name(s.name, s.key)}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
      )}

      <div className="space-y-3">
        <h3 className="font-semibold">{t('proposals.question.answers', 'Answers')}</h3>
        {answers.map((answer, index) => (
          <fieldset key={answer.id} className="space-y-3 rounded-md border border-border p-4" data-testid={`answer-${index}`}>
            <legend className="sr-only">{t('proposals.question.answerNumber', 'Answer {number}', { number: index + 1 })}</legend>
            <BilingualField
              id={`answer-${answer.id}-text`}
              label={t('proposals.question.answerNumber', 'Answer {number}', { number: index + 1 })}
              value={answer.text}
              maxLength={200}
              onChange={(v) => change(answer.id, { text: v })}
            />
            <BilingualField id={`answer-${answer.id}-hint`} label={t('proposals.question.hint', 'A line of help, if it needs one')} value={answer.hint} maxLength={500} onChange={(v) => change(answer.id, { hint: v })} />
            <OptionKeys
              id={`answer-${answer.id}-add`}
              label={t('proposals.question.adds', 'Adds')}
              placeholder={t('proposals.question.addsWhat', 'Add an option')}
              catalog={catalog}
              value={answer.add}
              taken={answer.remove}
              onChange={(add) => change(answer.id, { add })}
            />
            <OptionKeys
              id={`answer-${answer.id}-remove`}
              label={t('proposals.question.removes', 'Takes out')}
              placeholder={t('proposals.question.removesWhat', 'Take out an option')}
              catalog={catalog}
              value={answer.remove}
              taken={answer.add}
              onChange={(remove) => change(answer.id, { remove })}
            />
            {answers.length > 1 && (
              <Button type="button" variant="ghost" size="sm" onClick={() => setAnswers((all) => all.filter((a) => a.id !== answer.id))}>
                {t('proposals.question.removeAnswer', 'Remove this answer')}
              </Button>
            )}
          </fieldset>
        ))}
        {answers.length < MAX_ANSWERS && (
          <Button type="button" variant="outline" size="sm" data-testid="answer-new" onClick={() => setAnswers((all) => [...all, { id: Math.max(-1, ...all.map((a) => a.id)) + 1, text: {}, hint: {}, add: [], remove: [] }])}>
            <Icon name="plus" />
            {t('proposals.question.newAnswer', 'Add an answer')}
          </Button>
        )}
      </div>
    </FormDialog>
  );
}

/** Options by key: those chosen, each with a way to take it off, and a list to add from. */
function OptionKeys({
  id,
  label,
  placeholder,
  catalog,
  value,
  taken,
  onChange,
}: {
  id: string;
  label: string;
  placeholder: string;
  catalog: ProposalCatalog;
  value: string[];
  /** Chosen for the opposite, so not offered here. */
  taken: string[];
  onChange: (value: string[]) => void;
}) {
  const t = useTranslation('admin');
  const optionName = useOptionName(catalog);
  const left = (catalog.options ?? []).filter((o) => o.archived_at === null && !value.includes(o.key) && !taken.includes(o.key));

  return (
    <div className="space-y-1.5">
      <label htmlFor={id} className="text-xs font-semibold">
        {label}
      </label>
      {value.length > 0 && (
        <ul className="flex flex-wrap gap-2">
          {value.map((key) => (
            <li key={key} className="flex items-center gap-1 rounded-md border border-border ps-3 text-sm">
              <UserText>{optionName(key)}</UserText>
              <Button type="button" variant="ghost" size="icon-sm" aria-label={t('proposals.question.takeOff', 'Take {name} off', { name: optionName(key) })} onClick={() => onChange(value.filter((k) => k !== key))}>
                <Icon name="close" size={16} />
              </Button>
            </li>
          ))}
        </ul>
      )}
      {left.length > 0 && (
        <Select value="" onValueChange={(key) => onChange([...value, key])}>
          <SelectTrigger id={id} className="w-full sm:w-72">
            <SelectValue placeholder={placeholder} />
          </SelectTrigger>
          <SelectContent>
            {left.map((option) => (
              <SelectItem key={option.key} value={option.key}>
                {optionName(option.key)}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      )}
    </div>
  );
}
