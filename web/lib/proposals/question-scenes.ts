/**
 * The short animations a guided setup question can show (WHIT-1488, design
 * section 44 §12 P6). They come from the brand team
 * (`brand-ask-proposals.md`); until then the list is empty,
 * questions show none, and nobody is asked to choose one.
 *
 * To add one: put its file in `public/motion/`, its name in `MomentName`
 * (`packages/ui/src/lottie.tsx`), and a line here. `key` is what a question
 * keeps, so never change one that is in use.
 */

import type { MomentName } from '@whity/ui/lottie';

export interface QuestionScene {
  key: string;
  moment: MomentName;
  name: { en: string; ar: string };
}

export const QUESTION_SCENES: readonly QuestionScene[] = [];

/** The animation a question asks for, or null when it has none or it is gone. */
export function questionScene(key: string | null | undefined, scenes: readonly QuestionScene[] = QUESTION_SCENES): MomentName | null {
  return scenes.find((scene) => scene.key === key)?.moment ?? null;
}
