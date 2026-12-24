'use client';

/**
 * What a comparison of looks showed (WHIT-1819, docs/design/55-compare-two-looks.md
 * "What is measured"): one column for each look. The server never sends a
 * number for one to four people, and this says so instead of guessing.
 */
import type { components } from '@whity/api-client';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { Alert, AlertDescription, AlertTitle } from '@whity/ui/alert';
import { resolveText } from '@whity/plugin-sdk';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@whity/ui/table';
import { registeredWebExtensions } from '@/lib/plugin-web-extensions';

export type Comparison = components['schemas']['LookComparison'];
export type Result = components['schemas']['LookResult'];
type Column = Result['looks'][number];

/** The name a product gave a job, or null when that product isn't here any more. */
function jobLabel(job: string, language: string): string | null {
  const at = job.indexOf(':');
  const own = registeredWebExtensions()
    .find((extension) => extension.plugin === job.slice(0, at))
    ?.jobs?.find((item) => item.id === job.slice(at + 1));
  return own ? resolveText(own.label, language) : null;
}

export function LookResult({ comparison, result }: { comparison: Comparison; result: Result }) {
  const t = useTranslation('admin');
  const language = useLanguageCode() ?? 'en';
  const name = (skin: string) => resolveText(comparison.looks.find((look) => look.skin === skin)?.name, language) ?? skin;
  const few = t('looks.few', 'Under 5');
  const tooFew = t('looks.none', 'Too few to show');
  const count = (value: number | null) => (value === null ? few : String(value));
  const percent = (part: number, all: number) => (all > 0 ? `${Math.round((part * 100) / all)}%` : '0%');
  const time = (seconds: number) =>
    seconds < 90 ? t('looks.seconds', '{n} seconds', { n: String(seconds) }) : t('looks.minutes', '{n} minutes', { n: String(Math.round(seconds / 6) / 10) });

  const jobs = [...new Set(result.looks.flatMap((look) => look.jobs.map((job) => job.job)))];
  const rows: { id: string; label: string; hint?: string; cell: (look: Column) => string }[] = [
    { id: 'people', label: t('looks.row.people', 'People with this look first'), cell: (look) => count(look.people) },
    {
      id: 'kept',
      label: t('looks.row.kept', 'Tried both and use this one now'),
      hint: t('looks.row.keptHint', 'The main result'),
      cell: (look) => (look.kept === null || result.tried === null ? few : `${look.kept} (${percent(look.kept, result.tried)})`),
    },
    {
      id: 'never',
      label: t('looks.row.never', 'Never tried the other look'),
      cell: (look) => (look.people === null || look.tried === null ? few : String(look.people - look.tried)),
    },
    { id: 'ease', label: t('looks.row.ease', 'How easy it is, 1 to 5'), cell: (look) => (look.ease === null ? tooFew : String(look.ease)) },
    { id: 'answers', label: t('looks.row.answers', 'People who answered'), cell: (look) => count(look.answers) },
    { id: 'not-now', label: t('looks.row.notNow', 'People who chose “Not now”'), cell: (look) => count(look.not_now) },
    ...jobs.map((job) => ({
      id: job,
      label: jobLabel(job, language) ?? t('looks.row.otherJob', 'Another job, in {plugin}', { plugin: job.split(':')[0] }),
      hint: t('looks.row.jobHint', 'Finished, and the usual time'),
      cell: (look: Column) => {
        const own = look.jobs.find((item) => item.job === job);
        if (!own) return tooFew;
        const done = percent(own.finished, own.started);
        return own.seconds === null ? done : `${done} · ${time(own.seconds)}`;
      },
    })),
    { id: 'errors', label: t('looks.row.errors', 'Errors for each 100 days of use'), cell: (look) => (look.errors === null ? tooFew : String(look.errors)) },
  ];

  const more = result.more_kept === null ? null : name(result.more_kept);
  let title: string;
  let text: string;
  if (result.verdict === 'too_few') {
    title = t('looks.verdict.few', 'Too few people to tell');
    text =
      more === null
        ? t('looks.verdict.fewText', 'Fewer than 30 people for each look have tried both, so chance could decide the result.')
        : t('looks.verdict.fewMore', 'Most of those who tried both use “{look}” now. But fewer than 30 people for each look have tried both, so this could be chance.', { look: more });
  } else if (result.verdict === 'no_difference') {
    title = t('looks.verdict.same', 'No clear difference yet');
    text = t('looks.verdict.sameText', 'The difference among those who tried both could be chance.');
  } else {
    title = t('looks.verdict.clear', 'More people keep “{look}”', { look: name(result.verdict) });
    text = t('looks.verdict.clearText', 'The difference among those who tried both is larger than chance would make.');
  }

  return (
    <div className="grid gap-4" data-testid="look-result">
      <Alert data-testid="look-verdict">
        <AlertTitle>{title}</AlertTitle>
        <AlertDescription>{text}</AlertDescription>
      </Alert>
      {/* On a phone the measure is a line of its own, with each look and its number under it. */}
      <Table className="max-sm:block">
        <TableHeader className="max-sm:hidden">
          <TableRow>
            <TableHead>{t('looks.measure', 'What we counted')}</TableHead>
            {result.looks.map((look) => (
              <TableHead key={look.skin}>{name(look.skin)}</TableHead>
            ))}
          </TableRow>
        </TableHeader>
        <TableBody className="max-sm:block">
          {rows.map((row) => (
            <TableRow key={row.id} className="max-sm:flex max-sm:h-auto max-sm:flex-col max-sm:gap-1 max-sm:py-3">
              <TableCell className="whitespace-normal max-sm:h-auto max-sm:p-0 max-sm:font-medium">
                {row.label}
                {row.hint && <span className="block text-xs font-normal text-muted-foreground">{row.hint}</span>}
              </TableCell>
              {result.looks.map((look) => (
                <TableCell key={look.skin} className="max-sm:flex max-sm:h-auto max-sm:flex-wrap max-sm:justify-between max-sm:gap-x-3 max-sm:p-0 max-sm:whitespace-normal">
                  <span className="text-muted-foreground sm:hidden">{name(look.skin)}</span>
                  <span className="max-sm:ms-auto">{row.cell(look)}</span>
                </TableCell>
              ))}
            </TableRow>
          ))}
        </TableBody>
      </Table>
      {result.looks.map(
        (look) =>
          look.notes !== null && (
            <section key={look.skin} className="grid gap-2">
              <h3 className="text-sm font-semibold">{t('looks.notes', 'What people wrote about “{look}”', { look: name(look.skin) })}</h3>
              <ul className="grid list-disc gap-1 ps-5 text-sm">
                {look.notes.map((note, at) => (
                  <li key={at} dir="auto">
                    {note}
                  </li>
                ))}
              </ul>
            </section>
          )
      )}
      <p className="text-sm text-muted-foreground">
        {t('looks.privacy', 'Totals only. A group of under five people is never shown, and nobody can see who answered. Support reports aren’t counted here.')}
      </p>
    </div>
  );
}
