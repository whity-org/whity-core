# @whity/cli

## 0.3.1

### Patch Changes

- ec1ab52: A skin with numbers in circles centres their labels on a phone also when a note follows. A person’s avatar has a thin edge in the dark.
- a3735da: A skin's check shows the right form of a value. Its preview shows whole pages, draws the highlighter in the dark, and says when its port is in use instead of hanging. `whity skin make` says what to do when a skin is there already.
- 6cc8bbc: `whity skin check`, `whity skin preview` and `whity dev` say that `skin.json` is out of date only when there is a `skin.ts` it is built from. Editing `skin.json` by hand is fine.

## 0.3.0

### Minor Changes

- a85a361: Build a product on Whity: `whity new` makes a repository with a plugin, a screen, a skin and tests, `whity dev` runs it on a real Whity on your computer and reloads as you save, and `whity check` says whether it fits a Whity release. `whity skin` makes, checks, previews and builds its brand. A `skin.ts` needs Node 22.18 or newer; everything else runs on Node 20.
- 573ddb1: `@whity/ui/skin.css` draws a skin's icons, labels, marked titles, headline numbers, steps, tabs, badges and avatars. The kit names those parts with `data-slot`: `nav-icon`, `page-title`, `kpi`, `kpi-value`, `step`, `step-number`, `phone-tab`.
- c7a16d2: `Spinner` says its size as `data-size`, and `@whity/ui/skin.css` shows a skin's own loader in its place.
- a8a1640: `whity skin` makes, checks and previews a product's brand. `@whity/ui` has the component variants a skin chooses (`@whity/ui/skin.css`), and `LanguageProvider` takes the brand's own `words`.
