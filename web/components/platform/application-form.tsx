'use client';

/**
 * Applying to sell on a platform (design section 45 §4.2, MK.5): the platform's
 * own form and what its plugins ask, as one form, sent for the workspace the
 * person has open. With nothing to ask it is one button.
 */

import { useState } from 'react';
import { FormFill, formContentLanguage, type FillableField, type FormSectionSpec } from '@/components/forms/form-fill';
import type { Answer, LocalizedText, UploadedFileRef } from '@/components/forms/form-fields';
import { useRefusalMessage, type RefusalBody } from '@/components/forms/form-refusals';
import { api } from '@/lib/api/client';
import { useDirection } from '@/lib/direction-context';
import { PlatformRequestError, platformApi, refused, type PlatformField, type PlatformSignup } from '@/lib/platform/api';
import { useTranslation } from '@whity/features/i18n';
import { ContentDirection } from '@whity/ui/content-direction';
import { usePlatformErrorText } from './bits';

interface SignupForm {
  name?: LocalizedText | string | null;
  title?: LocalizedText | null;
  fields?: FillableField[];
  sections?: FormSectionSpec[];
}

/** A plugin's question beside the form's own, told apart by its key. */
const QUESTION = 'question:';

function questionField(question: PlatformField, position: number, yes: LocalizedText, no: LocalizedText): FillableField {
  const kinds: Record<string, string> = { long_text: 'textarea', number: 'number', choice: 'select', yes_no: 'select' };
  return {
    field_key: QUESTION + question.key,
    field_type: kinds[question.type] ?? 'text',
    label: question.label as LocalizedText,
    help_text: null,
    help_text_i18n: question.help as LocalizedText | null,
    is_required: question.required,
    options:
      question.type === 'yes_no'
        ? [
            { value: 'true', label: yes },
            { value: 'false', label: no },
          ]
        : question.choices.map((choice) => ({ value: choice.value, label: choice.label as LocalizedText })),
    multi_valued: false,
    position,
  };
}

/** What was typed, as the API takes it: numbers and yes or no as themselves, and nothing for what was left empty. */
export function applicationBody(answers: Record<string, Answer>, questions: PlatformField[]): { data: Record<string, unknown>; answers: Record<string, unknown> } {
  const data: Record<string, unknown> = {};
  const said: Record<string, unknown> = {};
  for (const [key, value] of Object.entries(answers)) {
    if (!key.startsWith(QUESTION)) {
      data[key] = value;
      continue;
    }
    const question = questions.find((one) => QUESTION + one.key === key);
    if (question === undefined || value === '') continue;
    said[question.key] = question.type === 'number' ? Number(value) : question.type === 'yes_no' ? value === 'true' : value;
  }
  return { data, answers: said };
}

export function ApplicationForm({ handle, signup, onSent }: { handle: string; signup: PlatformSignup; onSent: () => void }) {
  const t = useTranslation('admin');
  const { dir } = useDirection();
  const preferArabic = dir === 'rtl';
  const errorText = usePlatformErrorText();
  const formText = useRefusalMessage();
  const [answers, setAnswers] = useState<Record<string, Answer>>({});
  const form = (signup.form ?? {}) as SignupForm;
  const own = form.fields ?? [];
  const yes = { en: 'Yes', ar: 'نعم' };
  const no = { en: 'No', ar: 'لا' };
  const asked = signup.questions.map((question, index) => questionField(question, 100000 + index, yes, no));
  const fields = [...own, ...asked];
  const sections = form.sections ?? [];
  const content = formContentLanguage(form, fields, sections, preferArabic);

  const upload = async (file: File): Promise<UploadedFileRef> => {
    const body = new FormData();
    body.append('file', file);
    const { data, error, response } = await api.POST('/api/v1/platform/signup/{handle}/uploads', {
      params: { path: { handle } },
      body: body as never,
      bodySerializer: (b: unknown) => b as FormData,
    });
    if (!response.ok) {
      const failed = t('marketplace.apply.uploadFailed', 'That file could not be uploaded. Try again.');
      const refusal = refused({ error, response });
      // The file itself is judged as in any form; the platform's own reasons are worded here.
      const reason = (error as RefusalBody | undefined)?.details?.reason;
      throw new Error(reason !== undefined ? formText(error as RefusalBody, () => '', failed) : refusal.code === null ? failed : errorText(refusal));
    }
    return (data as unknown as { data: UploadedFileRef }).data;
  };

  const submit = async (given: Record<string, Answer>): Promise<RefusalBody | null> => {
    try {
      await platformApi.apply(handle, applicationBody(given, signup.questions));
      onSent();
      return null;
    } catch (e) {
      if (!(e instanceof PlatformRequestError)) throw e;
      // A question of the form says which; a plugin's says `answers.<key>`.
      if (e.field?.startsWith('answers.')) {
        return { error: errorText(e), details: { field_key: QUESTION + e.field.slice('answers.'.length) } };
      }
      return { ...(e.body as RefusalBody), error: errorText(e) };
    }
  };

  return (
    <ContentDirection content={content}>
      <FormFill
        fields={fields}
        sections={sections.length > 0 && asked.length > 0 ? [...sections, { key: 'questions', field_keys: asked.map((field) => field.field_key), title: { en: 'About selling here', ar: 'عن البيع هنا' } }] : sections}
        answers={answers}
        onAnswersChange={setAnswers}
        preferArabic={preferArabic}
        upload={upload}
        submitLabel={t('marketplace.apply.send', 'Send the application')}
        submit={submit}
      />
    </ContentDirection>
  );
}
