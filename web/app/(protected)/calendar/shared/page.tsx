'use client';

/**
 * /calendar/shared (WHIT-1565, WHIT-1582, design section 49 §9): the shared
 * calendars as an agenda (every calendar or one), the closures coming up, and
 * the categories (name, colour, whether they close the day). Anyone who can read the calendar sees the page; changing
 * categories needs `calendar:shared_manage` (the server's `may_manage`).
 *
 * A category is archived, never deleted, so every event keeps its colour.
 * Each change saves on its own and can be changed back, so nothing asks first
 * (section 21).
 */

import { useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { CalendarNav } from '@/components/calendar/calendar-nav';
import { CategorySwatch, useSharedWhen } from '@/components/calendar/shared-event';
import { ClosureLine, SharedAgenda } from '@/components/calendar/shared-agenda';
import { useCalendarAccess, useCalendarBasics } from '@/components/calendar/use-calendar-basics';
import { useCalendarWords } from '@/components/calendar/use-calendar-words';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import {
  CATEGORY_COLOURS,
  calendarsInLanguage,
  categoryColour,
  eventsInLanguage,
  sharedApi,
  type SharedCategory,
  type SharedEvent,
} from '@/lib/calendar/shared';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { BilingualInput, type BilingualValue } from '@whity/ui/bilingual-input';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Icon } from '@whity/ui/icon';
import { EmptyFirstTime, ReadOnlyNotice } from '@whity/ui/page-states';
import { Skeleton } from '@whity/ui/skeleton';
import { Switch } from '@whity/ui/switch';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { cleanLocalizedText } from '@whity/ui/localized-text';
import { safeTimeZone, zonedDate } from '@whity/features/datetime';
import { addDays, dateKey } from '@/lib/calendar/layout';

/** How far ahead the page lists closures. */
const CLOSURES_AHEAD_DAYS = 365;

export default function SharedCalendarsPage() {
  const t = useTranslation('calendar');
  const access = useCalendarAccess();
  const [reloadKey, setReloadKey] = useState(0);
  const loaded = useFetch(async () => {
    const [calendars, categories] = await Promise.all([sharedApi.calendars(), sharedApi.categories()]);
    return { calendars, categories };
  }, [reloadKey]);
  const [editing, setEditing] = useState<SharedCategory | 'new' | null>(null);
  const [closuresKey, setClosuresKey] = useState(0);
  const { addToast } = useToast();
  const basics = useCalendarBasics();
  const timeZone = basics.data?.timeZone ?? safeTimeZone(undefined);
  // Unit names in the reader's language (WHIT-1582).
  const language = useLanguageCode();
  const manage = loaded.data?.calendars.may_manage === true;

  if (!access.loading && !access.canRead) {
    return <NoAccess area={t('sharedPage.area', 'shared calendars')} permission="calendar:read" />;
  }

  return (
    <div className="space-y-4">
      <AdminHeader
        title={t('sharedPage.title', 'Shared calendars')}
        description={t(
          'sharedPage.description',
          'The workspace’s calendar and each unit’s calendar, for dates everyone shares: terms, exams, deadlines and closures. Categories give their events a colour; a category that closes the day closes it for bookings, opening hours and working days.'
        )}
        action={
          manage ? (
            <Button onClick={() => setEditing('new')} data-testid="shared-category-new">
              <Icon name="plus" />
              {t('sharedPage.newCategory', 'Add a category')}
            </Button>
          ) : undefined
        }
      />
      <CalendarNav active="shared" />
      {loaded.data !== null && !manage && (
        <ReadOnlyNotice
          title={t('sharedPage.readOnly.title', 'You can see the categories but not change them')}
          description={t('sharedPage.readOnly.description', 'Ask someone who runs the workspace.')}
        />
      )}
      {loaded.error ? (
        <LoadProblem
          forbidden={loaded.forbidden}
          message={t('sharedPage.error', 'The shared calendars could not be loaded.')}
          onRetry={loaded.refetch}
          area={t('sharedPage.area', 'shared calendars')}
        />
      ) : loaded.data === null ? (
        <Skeleton className="h-64 w-full rounded-card" role="status" aria-busy="true" aria-label={t('sharedPage.loading', 'Loading the shared calendars')} />
      ) : (
        <>
          <SharedAgenda
            calendars={calendarsInLanguage(loaded.data.calendars, language)}
            categories={loaded.data.categories}
            timeZone={timeZone}
            onChanged={(message) => {
              addToast(message, 'success');
              setClosuresKey((k) => k + 1);
            }}
          />
          <UpcomingClosures reloadKey={closuresKey} />
          <Categories categories={loaded.data.categories} manage={manage} onEdit={setEditing} onChanged={() => setReloadKey((k) => k + 1)} />
        </>
      )}
      {editing !== null && (
        <CategoryDialog
          category={editing === 'new' ? null : editing}
          onClose={() => setEditing(null)}
          onSaved={() => {
            setEditing(null);
            setReloadKey((k) => k + 1);
          }}
        />
      )}
    </div>
  );
}

function Categories({
  categories,
  manage,
  onEdit,
  onChanged,
}: {
  categories: SharedCategory[];
  manage: boolean;
  onEdit: (category: SharedCategory) => void;
  onChanged: () => void;
}) {
  const t = useTranslation('calendar');
  const words = useCalendarWords();
  const { addToast } = useToast();
  const [busy, setBusy] = useState<number | null>(null);

  const archive = async (category: SharedCategory, archived: boolean) => {
    setBusy(category.id);
    try {
      await sharedApi.updateCategory(category.id, { archived });
      addToast(archived ? t('sharedPage.archived', 'Category archived') : t('sharedPage.restored', 'Category brought back'), 'success');
      onChanged();
    } catch (error) {
      addToast(words.errorText(error, t('sharedPage.saveFailed', 'That could not be saved. Try again.')), 'error');
    } finally {
      setBusy(null);
    }
  };

  return (
    <Card data-testid="shared-categories">
      <CardHeader>
        <CardTitle>{t('sharedPage.categories', 'Categories')}</CardTitle>
        <CardDescription>{t('sharedPage.categoriesHint', 'Archived categories keep their events and colours, but new events can’t use them.')}</CardDescription>
      </CardHeader>
      <CardContent className="p-0">
        <ul className="m-0 list-none p-0">
          {categories.map((category) => (
            <li key={category.id} className="flex min-h-12 items-center gap-3 border-t border-divider px-6 py-2" data-testid="shared-category-row">
              <CategorySwatch colour={category.colour} />
              <span className={category.archived ? 'min-w-0 flex-1 truncate text-muted-foreground' : 'min-w-0 flex-1 truncate'}>
                {words.label(category.names as Record<string, string>)}
                {category.closes && <small className="ms-2 text-xs text-muted-foreground">{t('sharedPage.closes', 'Closes the day')}</small>}
                {category.archived && <small className="ms-2 text-xs text-muted-foreground">{t('sharedPage.archivedTag', 'Archived')}</small>}
              </span>
              {manage && (
                <>
                  <Button variant="outline" size="sm" onClick={() => onEdit(category)} disabled={category.archived} data-testid="shared-category-edit">
                    {t('shared.edit', 'Edit')}
                  </Button>
                  <Button variant="ghost" size="sm" loading={busy === category.id} onClick={() => void archive(category, !category.archived)}>
                    {category.archived ? t('sharedPage.restore', 'Bring back') : t('sharedPage.archive', 'Archive')}
                  </Button>
                </>
              )}
            </li>
          ))}
        </ul>
      </CardContent>
    </Card>
  );
}

function UpcomingClosures({ reloadKey }: { reloadKey: number }) {
  const language = useLanguageCode();
  const t = useTranslation('calendar');
  const words = useCalendarWords();
  const basics = useCalendarBasics();
  const timeZone = basics.data?.timeZone ?? safeTimeZone(undefined);
  const when = useSharedWhen(timeZone);
  const closures = useFetch(async () => {
    const today = zonedDate(timeZone);
    const events = await sharedApi.events(dateKey(today), dateKey(addDays(today, CLOSURES_AHEAD_DAYS)));
    return events.filter((event: SharedEvent) => event.is_closure);
  }, [timeZone, reloadKey]);
  const shown = closures.data === null ? null : eventsInLanguage(closures.data, language);

  return (
    <Card data-testid="shared-closures">
      <CardHeader>
        <CardTitle>{t('sharedPage.closures', 'Coming closures')}</CardTitle>
        <CardDescription>{t('sharedPage.closuresHint', 'Days closed in a calendar you see, for the next year. Add one from the calendar, in a category that closes the day.')}</CardDescription>
      </CardHeader>
      <CardContent className="p-0">
        {closures.error ? (
          <p className="m-0 px-6 pb-4 text-sm text-muted-foreground">{t('sharedPage.closuresError', 'The closures could not be loaded.')}</p>
        ) : shown === null ? (
          <Skeleton className="mx-6 mb-4 h-24" />
        ) : shown.length === 0 ? (
          <div className="px-6 pb-4">
            <EmptyFirstTime icon="calendar" title={t('sharedPage.noClosures', 'No closures coming')} description={t('sharedPage.noClosuresHint', 'Holidays and other closed days appear here once they are on a shared calendar.')} />
          </div>
        ) : (
          <ul className="m-0 list-none p-0">
            {shown.map((event) => (
              <li key={event.id} className="flex min-h-12 items-center gap-3 border-t border-divider px-6 py-2" data-testid="shared-closure-row">
                <span aria-hidden="true" className="size-3 shrink-0 rounded-[3px]" style={{ background: categoryColour(event.category.colour) }} />
                <span className="min-w-0 flex-1">
                  <span className="block truncate">{words.label(event.titles as Record<string, string>)}</span>
                  <small className="block text-xs text-muted-foreground">
                    {when(event)} · {event.ou?.name ?? t('shared.workspace', 'Workspace calendar')}
                  </small>
                  <ClosureLine event={event} />
                </span>
                <Link
                  // @date-display-ignore: a calendar day in a link's address, not a date shown to the reader
                  href={`/calendar?date=${event.start_date}`}
                  className="text-sm text-primary underline-offset-4 hover:underline"
                >
                  {t('sharedPage.open', 'Open in the calendar')}
                </Link>
              </li>
            ))}
          </ul>
        )}
      </CardContent>
    </Card>
  );
}

function CategoryDialog({ category, onClose, onSaved }: { category: SharedCategory | null; onClose: () => void; onSaved: () => void }) {
  const t = useTranslation('calendar');
  const words = useCalendarWords();
  const { addToast } = useToast();
  const [names, setNames] = useState<BilingualValue>({ en: category?.names.en ?? '', ar: category?.names.ar ?? '' });
  const [colour, setColour] = useState(category?.colour ?? 1);
  const [closes, setCloses] = useState(category?.closes ?? false);
  const [saving, setSaving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const save = async () => {
    const clean = cleanLocalizedText(names);
    if (Object.keys(clean).length === 0) return setProblem(t('sharedPage.needName', 'Give the category a name, in English or Arabic.'));
    setSaving(true);
    setProblem(null);
    try {
      if (category === null) await sharedApi.createCategory({ names: clean, colour, closes });
      else await sharedApi.updateCategory(category.id, { names: clean, colour, closes });
      addToast(t('sharedPage.saved', 'Category saved'), 'success');
      onSaved();
    } catch (error) {
      setProblem(words.errorText(error, t('sharedPage.saveFailed', 'That could not be saved. Try again.')));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-w-lg" data-testid="shared-category-dialog">
        <DialogHeader>
          <DialogTitle>{category === null ? t('sharedPage.newCategory', 'Add a category') : t('sharedPage.editCategory', 'Change category')}</DialogTitle>
          <DialogDescription>{t('sharedPage.categoryHint', 'Its colour and name are written on every event in it.')}</DialogDescription>
        </DialogHeader>
        <form
          className="space-y-4"
          onSubmit={(e) => {
            e.preventDefault();
            void save();
          }}
        >
          <fieldset disabled={saving} className="space-y-4">
            <BilingualInput id="shared-category-name" label={t('sharedPage.field.name', 'Name')} value={names} onChange={setNames} required />
            <div role="radiogroup" aria-label={t('sharedPage.field.colour', 'Colour')} className="space-y-1">
              <span className="text-sm font-medium text-foreground">{t('sharedPage.field.colour', 'Colour')}</span>
              <div className="flex gap-2">
                {Array.from({ length: CATEGORY_COLOURS }, (_, i) => i + 1).map((n) => (
                  <button
                    key={n}
                    type="button"
                    role="radio"
                    aria-checked={colour === n}
                    aria-label={t('sharedPage.colourN', 'Colour {n}', { n: String(n) })}
                    onClick={() => setColour(n)}
                    className="grid size-10 place-items-center rounded-full border-2 outline-none focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                    style={{ borderColor: colour === n ? 'var(--foreground)' : 'transparent' }}
                    data-testid="shared-category-colour"
                  >
                    <span className="size-7 rounded-full" style={{ background: categoryColour(n) }} />
                  </button>
                ))}
              </div>
            </div>
            <label className="flex min-h-10 items-center justify-between gap-3">
              <span>
                <span className="block text-sm font-medium text-foreground">{t('sharedPage.field.closes', 'Closes the day')}</span>
                <small className="block text-xs text-muted-foreground">{t('sharedPage.field.closesHint', 'Its all-day events close the day for bookings, opening hours and working days.')}</small>
              </span>
              <Switch checked={closes} onCheckedChange={setCloses} aria-label={t('sharedPage.field.closes', 'Closes the day')} />
            </label>
          </fieldset>
          {problem && (
            <Alert variant="destructive">
              <AlertDescription>{problem}</AlertDescription>
            </Alert>
          )}
          <DialogFooter className="gap-2">
            <Button type="button" variant="outline" onClick={onClose} disabled={saving}>
              {t('action.cancel', 'Cancel')}
            </Button>
            <Button type="submit" loading={saving} data-testid="shared-category-save">
              {t('sharedPage.saveCategory', 'Save category')}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
