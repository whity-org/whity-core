/**
 * How the guided way splits a form into screens.
 *
 * A short form gets one question per screen. On a long one that is a hundred
 * screens and as many taps on Next, so short questions that follow each other in
 * the same section share a screen (WHIT-1709). A question that needs room or
 * thought, such as a long list of choices or a table, still has a screen to itself.
 *
 * The split comes from the form as it is written, not from the answers, so
 * questions never move to another screen while somebody is answering.
 */

import type { FillableField, FormSectionSpec } from '@/components/forms/form-fill';

/** A form with at least this many questions, hidden ones included, groups its short ones. */
export const LONG_FORM_MIN = 20;

/** How much fits on one screen: four one-line questions, or two that take a paragraph. */
const SCREEN_ROOM = 4;
/** Help text longer than this takes the room of another question. */
const LONG_HELP = 160;
/** A question with up to this many follow-ups shows them under itself. */
const FOLLOW_UPS_MAX = 2;
/** A single choice this short is one row of buttons. */
const ROW_CHOICES_MAX = 3;
const ROW_LABEL_MAX = 24;

function longestLabel(option: FillableField['options'][number]): number {
  if (typeof option === 'string') return option.length;
  if (typeof option.label === 'string') return option.label.length;

  return Math.max(0, ...Object.values(option.label ?? {}).map((text) => (text ?? '').length));
}

/** A single choice that fits one row of buttons, such as Yes, No and N/A. */
export function isRowChoice(field: FillableField): boolean {
  return (
    field.field_type === 'select' &&
    !field.multi_valued &&
    field.options.length > 0 &&
    field.options.length <= ROW_CHOICES_MAX &&
    field.options.every((option) => longestLabel(option) <= ROW_LABEL_MAX)
  );
}

function helpLength(field: FillableField): number {
  const translated = Array.isArray(field.help_text_i18n) ? [] : Object.values(field.help_text_i18n ?? {});

  return Math.max((field.help_text ?? '').length, ...translated.map((text) => (text ?? '').length));
}

function room(field: FillableField): number {
  const help = helpLength(field) > LONG_HELP ? 1 : 0;
  switch (field.field_type) {
    case 'textarea':
    case 'file':
    case 'signature':
      return 2 + help;
    case 'select':
      return isRowChoice(field) ? 1 + help : SCREEN_ROOM;
    case 'multiselect':
    case 'repeating':
      return SCREEN_ROOM;
    case 'checkbox':
      return help > 0 ? SCREEN_ROOM : 1;
    default:
      return 1 + help;
  }
}

export interface GuidedScreen {
  /** Every question on this screen, asked right now or not. */
  keys: string[];
  /** The others are follow-ups of the first, and are drawn under it. */
  single: boolean;
}

/** The screens of a form, from its questions in order. */
export function guidedScreens(ordered: FillableField[], sections: FormSectionSpec[]): GuidedScreen[] {
  const byKey = new Map(ordered.map((field) => [field.field_key, field]));
  const groups = sections.map((section) => section.field_keys.flatMap((key) => byKey.get(key) ?? []));
  const listed = new Set(groups.flat().map((field) => field.field_key));
  groups.push(ordered.filter((field) => !listed.has(field.field_key)));

  if (ordered.length < LONG_FORM_MIN) {
    return groups.flat().map((field) => ({ keys: [field.field_key], single: true }));
  }

  const followUps = new Map<string, number>();
  for (const field of ordered) {
    const controller = field.visible_when?.field;
    if (controller !== undefined) followUps.set(controller, (followUps.get(controller) ?? 0) + 1);
  }

  const screens: GuidedScreen[] = [];
  for (const group of groups) {
    let screen: GuidedScreen | null = null;
    let left = 0;
    /** The question before this one, when what follows it may be its follow-up. */
    let leader: string | null = null;
    for (const field of group) {
      const key = field.field_key;
      const controller = field.visible_when?.field;
      if (screen !== null && controller !== undefined && controller === leader && (followUps.get(controller) ?? 0) <= FOLLOW_UPS_MAX) {
        screen.keys.push(key);
        continue;
      }
      // Questions that depend on one on this screen start the next, so an answer
      // never makes a screen grow by more than its own follow-ups.
      const opensMore = controller !== undefined && screen?.keys.includes(controller) === true;
      const needed = room(field);
      if (screen === null || opensMore || needed > left) {
        screen = { keys: [], single: true };
        screens.push(screen);
        left = SCREEN_ROOM;
      } else {
        screen.single = false;
      }
      screen.keys.push(key);
      left -= needed;
      leader = key;
    }
  }

  return screens;
}
