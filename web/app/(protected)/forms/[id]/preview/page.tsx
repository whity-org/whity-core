'use client';

/**
 * A form as the person filling it in would see it, for the author checking their
 * work (`GET /api/v1/forms/{id}/preview`, `forms:manage`). It works for a draft,
 * which the real fill page refuses. Nothing here is sent: the button says so.
 */

import { use, useEffect, useMemo, useState } from 'react';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import type { FormBannerValue } from '@whity/features/forms';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { useDirection } from '@/lib/direction-context';
import { api } from '@/lib/api/client';
import { useTranslation } from '@whity/features/i18n';
import { useLocalizedUnits, type UnitNames } from '@/hooks/useLocalizedUnits';
import { type Answer, type LocalizedText, type ReferenceOption } from '@/components/forms/form-fields';
import { FormFill, formContentLanguage, type FillableField, type FormSectionSpec } from '@/components/forms/form-fill';
import type { SuggestedMarks, Suggestions } from '@/components/forms/suggestions';
import { FormHeading } from '@/components/forms/form-heading';
import { ContentDirection } from '@whity/ui/content-direction';
import type { RefusalBody } from '@/components/forms/form-refusals';
import { localizedText } from '@whity/ui/localized-text';

/** A unit from `GET /api/ous`, reduced to what the `ou_ref` picker reads. */
type UnitRow = UnitNames & { id: number; ou_type_key?: string | null };

interface PreviewForm {
  form: {
    name: LocalizedText | string | null;
    description: string | null;
    description_i18n?: LocalizedText | [] | null;
    submit_label?: LocalizedText | null;
    /** The heading and picture written for the person filling it in (WHIT-944). */
    title?: LocalizedText | null;
    banner?: FormBannerValue | null;
  };
  fields: FillableField[];
  sections: FormSectionSpec[];
  /** WHIT-1688: the workspace offers the guided way (beta), so the preview does too. */
  guided_mode?: boolean;
  /** WHIT-1710: suggested answers, worked out for whoever is looking. */
  suggestions?: Suggestions;
}

export default function PreviewFormPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params);
  const { dir } = useDirection();
  const preferArabic = dir === 'rtl';
  const t = useTranslation('forms');

  const [rendered, setRendered] = useState<PreviewForm | null>(null);
  const [failed, setFailed] = useState(false);
  // The title and description show in full at the form's start only.
  const [atStart, setAtStart] = useState(true);
  const [answers, setAnswers] = useState<Record<string, Answer>>({});
  const [marks, setMarks] = useState<SuggestedMarks>({});
  const [unitRows, setUnitRows] = useState<UnitRow[]>([]);
  const localizedUnits = useLocalizedUnits(unitRows);
  const units = useMemo<ReferenceOption[]>(
    () => localizedUnits.map((ou) => ({ value: String(ou.id), label: ou.name, type: ou.ou_type_key ?? null })),
    [localizedUnits]
  );

  useEffect(() => {
    let cancelled = false;

    api.GET('/api/v1/forms/{id}/preview', { params: { path: { id: Number(id) } } })
      .then(({ data, error, response }) => {
        const body = ((data ?? error ?? {}) as unknown) as { data?: PreviewForm };
        if (cancelled) return;
        if (!response.ok || !body.data) setFailed(true);
        else setRendered(body.data);
      })
      .catch(() => {
        if (!cancelled) setFailed(true);
      });

    api.GET('/api/v1/ous')
      .then(({ data, response }) => {
        if (!response.ok) return;
        const body = (data ?? {}) as {
          data?: Array<Partial<UnitRow>>;
        };
        if (cancelled) return;
        setUnitRows(
          (body.data ?? []).filter((ou): ou is UnitRow =>
            typeof ou.id === 'number' && typeof ou.name === 'string')
        );
      })
      .catch(() => {});

    return () => {
      cancelled = true;
    };
  }, [id]);

  if (failed) {
    return (
      <Card>
        <CardHeader>
          <CardTitle>{t('preview.failed', 'This preview could not be opened')}</CardTitle>
          <CardDescription>{t('preview.failed.body', 'Check that you may manage forms, then try again.')}</CardDescription>
        </CardHeader>
      </Card>
    );
  }
  if (rendered === null) {
    return (
      <Card>
        <CardContent className="py-10 text-center text-sm text-muted-foreground">{t('fill.loading', 'Loading…')}</CardContent>
      </Card>
    );
  }

  const title =
    localizedText(rendered.form.title ?? null, preferArabic ? 'ar' : 'en') || localizedText(rendered.form.name, preferArabic ? 'ar' : 'en') || t('fill.untitled', 'Form');
  const translatedDescription = Array.isArray(rendered.form.description_i18n) ? null : rendered.form.description_i18n;
  const description = localizedText(translatedDescription, preferArabic ? 'ar' : 'en') || rendered.form.description;
  const submitLabel = localizedText(rendered.form.submit_label, preferArabic ? 'ar' : 'en') || t('fill.send', 'Send');
  // WHIT-1379: the form reads in its own language's direction; the page around it keeps the interface's.
  const content = formContentLanguage(rendered.form, rendered.fields, rendered.sections ?? [], preferArabic);

  async function nothingIsSent(): Promise<RefusalBody | null> {
    return { error: t('preview.nothingSent', 'This is a preview. Nothing was sent.') };
  }

  return (
    <div className="mx-auto w-full max-w-2xl space-y-4">
      <Alert>
        <AlertDescription>
          {t('preview.banner', 'Preview: this is how the saved form looks to the person filling it in. Nothing you enter here is sent.')}
        </AlertDescription>
      </Alert>
      {/* Clipped, not hidden: a hidden edge would stop the form's bars from sticking. */}
      <Card className="overflow-clip">
        <FormHeading atStart={atStart} title={title} description={description} banner={rendered.form.banner} content={content} />
        <CardContent>
          <ContentDirection content={content}>
            <FormFill
              fields={rendered.fields}
              sections={rendered.sections ?? []}
              answers={answers}
              onAnswersChange={(next, nextMarks) => {
                setAnswers(next);
                setMarks(nextMarks);
              }}
              suggestions={rendered.suggestions}
              suggestedMarks={marks}
              preferArabic={preferArabic}
              references={{ ou_ref: units }}
              upload={async () => {
                throw new Error(t('preview.noUploads', 'Files are not uploaded in a preview.'));
              }}
              submitLabel={submitLabel}
              submit={nothingIsSent}
              onAtStart={setAtStart}
              guidedAvailable={rendered.guided_mode === true}
            />
          </ContentDirection>
        </CardContent>
      </Card>
    </div>
  );
}
