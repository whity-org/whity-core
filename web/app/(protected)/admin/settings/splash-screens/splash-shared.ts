import type { components } from '@whity/api-client';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';

export type Splash = components['schemas']['Splash'];
export type SplashSettings = components['schemas']['SplashSettings'];
export type SplashKind = NonNullable<Splash['kind']>;
/** The operator's kinds a workspace may turn off. A required notice has no switch. */
export type SwitchKind = keyof SplashSettings['shows'];
export const SWITCH_KINDS: readonly SwitchKind[] = ['new', 'tips', 'offers'];

export const SPLASHES_HREF = '/admin/settings/splash-screens';

export type SplashState = 'draft' | 'soon' | 'published' | 'ended';

/** A published one that waits for its first day says so. `today` is a day such as 2027-01-31. */
export function splashState(splash: Splash, today: string): SplashState {
  return splash.status === 'published' && splash.starts_on !== null && splash.starts_on > today ? 'soon' : splash.status;
}

/** The words the list and the editor share. */
export function useSplashWords(operator: boolean) {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return {
    /** What the author calls it: its heading, in their language first. */
    name(splash: Pick<Splash, 'texts'>): string {
      const [first, second] = language === 'ar' ? [splash.texts.ar, splash.texts.en] : [splash.texts.en, splash.texts.ar];
      return first.heading || second.heading || t('splashes.unnamed', 'No heading yet');
    },
    kind(kind: SplashKind): string {
      switch (kind) {
        case 'required':
          return t('splashes.kind.required', 'Required notice');
        case 'new':
          return t('splashes.kind.new', 'What’s new');
        case 'tips':
          return t('splashes.kind.tips', 'Tips and training');
        case 'offers':
          return t('splashes.kind.offers', 'Offers and marketing');
      }
    },
    /** For the operator: where a kind is not shown. Totals of workspaces, never which ones. */
    reaches(kind: Splash['kind'], hiddenIn: SplashSettings['hidden_in']): string {
      if (kind === null) return t('splashes.reaches.none', 'Choose what kind it is to see which workspaces show it.');
      if (kind === 'required') return t('splashes.reaches.required', 'Shown in every workspace, on every plan, before any other splash screen.');
      const count = hiddenIn?.[kind] ?? 0;
      const values = { kind: this.kind(kind), count: String(count) };
      if (count === 0) return t('splashes.reaches.all', 'No workspace has turned off “{kind}”.', values);
      if (count === 1) return t('splashes.reaches.one', 'Not shown in 1 workspace that turned off “{kind}”.', values);
      return t('splashes.reaches.many', 'Not shown in {count} workspaces that turned off “{kind}”.', values);
    },
    who(splash: Pick<Splash, 'reach' | 'role_ids'>, roles: SplashSettings['roles']): string {
      if (splash.reach === 'admins') return t('splashes.who.admins', 'People who run each workspace');
      if (operator) return t('splashes.who.everywhere', 'All staff of every workspace');
      if (splash.reach === 'all') return t('splashes.who.all', 'All staff');
      const names = roles.filter((role) => splash.role_ids.includes(role.id)).map((role) => role.name);
      return names.join(language === 'ar' ? '، ' : ', ') || t('splashes.who.none', 'No role chosen');
    },
    /** Why the server refused, by field: `{error, details: {fields}}`. */
    refusal(error: unknown): { message: string; fields: Record<string, string> } {
      const body = (error ?? {}) as { error?: unknown; details?: { fields?: Record<string, string> } };
      const fields = Object.fromEntries(
        Object.entries(body.details?.fields ?? {}).map(([field, said]) => {
          if (field.startsWith('texts.')) return [field, t('splashes.wrong.text', 'Write this before publishing.')];
          switch (field) {
            case 'picture':
              return [field, t('splashes.wrong.picture', 'Add a picture before publishing.')];
            case 'file':
              return [field, t('splashes.wrong.file', 'Use a PNG, JPEG or WebP picture of 5 MB or less.')];
            case 'link':
              return [field, t('splashes.wrong.link', 'Use a page in {product} that starts with /, or an address that starts with https://.')];
            case 'kind':
              return [field, t('splashes.wrong.kind', 'Choose what kind it is.')];
            case 'notice_for':
              return [field, t('splashes.wrong.noticeFor', 'Choose what it is about.')];
            case 'reason':
              return [field, t('splashes.wrong.reason', 'Say why everybody must see it.')];
            case 'role_ids':
              return [field, t('splashes.wrong.roles', 'Choose at least one role.')];
            case 'starts_on':
            case 'ends_on':
              return [field, t('splashes.wrong.day', 'The last day can’t be before the first day or in the past.')];
            default:
              return [field, said];
          }
        })
      );
      const message =
        Object.keys(fields).length > 0
          ? t('splashes.wrong', 'Some fields need fixing.')
          : typeof body.error === 'string'
            ? body.error
            : t('splashes.failed', 'That didn’t work. Try again.');
      return { message, fields };
    },
  };
}
