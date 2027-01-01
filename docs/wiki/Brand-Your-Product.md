# Brand your product: skins

A **skin** is one folder that makes Whity look like your product: your exact
colour, your fonts, your logo, the shape of buttons, cards and tables, a menu
at the side or across the top, the sign-in page, and your own words. It is data
and files, never CSS or scripts. When Whity changes a screen, your brand is
still on it.

A product's plugin ships the skin, and `product.json` chooses it. Skins need
plugin SDK 1.238, which came with Whity 0.2.41. The full format and its reasons are in [50-skins](../design/50-skins.md).

## Start

`whity new` makes a product with a skin already in `plugin/skin/`. For a
product you already have, start from one colour or a logo. To start again,
delete the folder first, or name another one, such as `plugin/skin-2`:

```bash
npx @whity/cli skin make --colour "#0f766e"
npx @whity/cli skin make --logo brand/logo.svg --feel formal
```

`--feel` is `calm`, `bold`, `formal` or `friendly`: shapes, type and spacing
that belong together. Change any of it afterwards. Then:

| Command | What it does |
|---|---|
| `whity skin preview` | Shows it in the browser in light, dark, Arabic and phone width, following each save |
| `whity skin check` | Says what is wrong and how to fix it, and lists screens that write their own colours |
| `whity skin words "New contact"` | Finds the key of a text, to change its words |
| `whity skin build` | Writes `skin.json` from a `skin.ts`, if you prefer TypeScript |

None of them starts Whity. `whity dev` shows the skin in the real app, and
`whity check` tests it on the release you ship.

Three things make the app use it:

1. The folder is in the plugin: `plugin/skin/skin.json` and `plugin/skin/assets/`.
2. The plugin says so. With a `plugin.json`, `"skins": ["skin"]`. With a PHP
   class, implement `PluginSkinsInterface`:

   ```php
   public function getSkins(): array
   {
       return [__DIR__ . '/skin'];
   }
   ```
3. `product.json` names its id: `"skin": "learnco.brand"`. It replaces `theme`.

## What you can set

Everything is optional except `id`, `version` and `name`. You can edit
`skin.json` by hand. When a value has the wrong form, `whity skin check` shows
the right one.

| Key | What it does |
|---|---|
| `brand` | The colour, kept exactly as you give it, the logo and the small mark, for light and dark, and the name |
| `theme` | Colours, shape, spacing, shadow and motion, the same as a [theme file](../design/30-themes.md) |
| `fonts`, `typography` | Your own woff2 fonts, for headings or all text, in Latin and Arabic |
| `icons` | How icons are drawn, what stands behind the menu's, and your own (SDK 1.257) |
| `components` | How a button, card, table, field, the open menu entry, a headline number, a step, a tab, a badge, an avatar and a page's header are drawn |
| `shell` | The menu at the side or on top, its tone, its order and its labels, by role |
| `signIn` | Picture beside, picture behind, a card, or a letterhead; artwork and a headline |
| `art` | The drawing on empty lists and error pages |
| `words` | Your words for Whity's texts: "Patients" for "Contacts" |

The keys that take one of a few names:

| Key | Choices |
|---|---|
| `components.button` | `filled`, `tonal`, `poster`, `ruled`, `flat`, `bold` |
| `components.card` | `bordered`, `raised`, `tinted`, `ruled`, `outlined` |
| `components.table` | `lines`, `striped`, `cards`, `ledger` |
| `components.field` | `boxed`, `filled`, `underlined`, `soft` |
| `components.navigation` | `tint`, `pill`, `bar`, `underline`, `raised`, `icon` |
| `components.stat` | `boxed`, `circle`, `large`, `strip`, `figure` |
| `components.step` | `dots`, `ring`, `pill`, `line` |
| `components.tab` | `line`, `pill`, `boxed`, `segmented` |
| `components.badge` | `tint`, `outlined`, `plain` |
| `components.avatar` | `round`, `square` |
| `components.header` | `line`, `rule`, `plain` |
| `components.featured` | `brand`, `ink`, `tint` |
| `components.action` | `plain`, `highlighter`, `brand` |
| `typography.headingCase` | `normal`, `upper` |
| `typography.headingScale` | `standard`, `loud`, `poster` |
| `typography.headingWeight` | `300`, `400`, `500`, `600`, `700`, `800`, `900` |
| `typography.headingMark` | `none`, `marker`, `block` |
| `typography.labelWeight` | `500`, `600`, `700`, `800` |
| `typography.textLine` | `standard`, `open` |
| `typography.numbers` | `mono`, `text`, `heading` |
| `icons.weight` | `standard`, `light`, `bold` |
| `icons.ends` | `round`, `square` |
| `icons.fill` | `outline`, `two-tone` |
| `icons.container` | `none`, `tile`, `circle` |
| `icons.open` | `plain`, `filled` |
| `shell.layout` | `sidebar`, `topbar`, `rail` (drawn as `sidebar` for now) |
| `shell.tone` | `page`, `ink`, `brand` |
| `signIn.layout` | `split`, `cover`, `centred`, `letterhead` |

The key goes inside its group: `"components": { "button": "tonal" }`. Leave a
key out for Whity's own look.

Good to know:

- **Whity keeps text readable.** When a label can't be read on your colour, it
  uses the nearest shade that can, and `whity skin check` lists each one. Your
  brand colour itself is never changed.
- **Give every text in English and Arabic.** Without `ar`, Arabic readers see
  the English. A font needs Arabic letters too; name another face for Arabic if
  yours has none.
- **Give the logo a dark version** when its letters are dark. With only
  `light`, the same file is used on a dark page, where they can't be read.
- **Give a wordmark in both alphabets.** `logo`, `mark`, `artwork` and `empty`
  take a version for a language, and every other language shows the default
  (SDK 1.248):

  ```json
  "logo": {
    "light": "assets/logo.svg", "dark": "assets/logo-dark.svg",
    "ar": { "light": "assets/logo-ar.svg", "dark": "assets/logo-ar-dark.svg" }
  }
  ```

  `whity skin check` says so when the logo is one file. If one file is right for
  both, name it again under `ar`.
- **The app's icon** goes in `brand.icon` (SDK 1.256): SVG or PNG, square, with
  its background to the edges. `app` is the icon, `maskable` the same with the
  symbol inside the central 80% circle for phones that cut icons to a shape,
  and `tab` one that reads at 16 pixels. Without it your mark stands on white.
- **A logo for where you stand alone** goes in `brand.standalone` (SDK 1.256),
  such as one that also names the company behind the product. It shows at
  sign-in, on error pages and offline, 44 pixels tall; the menu keeps `logo`.
- **Your loader** goes in `brand.loader` (SDK 1.256), an animated SVG. Slow it
  down inside the file under `@media (prefers-reduced-motion: reduce)`. The
  small spinner inside a button stays Whity's.
- **Drawings** (SDK 1.256): `art.empty` for empty lists, `art.error` for error
  pages, `art.home` beside the greeting on Home.
- **Bold headings** come from your own heading font: give it a file with
  `"weight": 700` (SDK 1.253). Whity's faces stop at 600, and text never goes
  above it.
- **Your near-black** goes in `brand.ink` (SDK 1.253). It is the text on your
  colour where it reads, and the ground of a menu with `"tone": "ink"`.
- **Figures** in tables and totals use a fixed-width face. For your own, set
  `"numbers": "text"` in `typography` (SDK 1.253).
- **Icons** (SDK 1.257): `icons.weight`, `ends` and `fill` change every icon.
  `container` puts a `tile` or a `circle` behind the menu's, and `open: "filled"`
  fills the open page's. Your own go in `icons.files`, by the name of the icon:
  `"home": "assets/home.svg"`. Only the shape counts: it takes the colour of the
  text beside it, and turns round in Arabic where Whity's does.
- **The card that matters most** (SDK 1.295): a plugin's page marks one card or
  number tile with `featured: true`, and `components.featured` says how it
  looks: on your main colour, on your dark, or on a soft tint. Mark one per page. With
  tinted cards take `brand` or `ink`, so it still stands out.
- **The button on that card** (SDK 1.299): `components.action` puts its main
  button in your `highlighter` (a pale brand colour goes there) or main colour,
  with that colour's own words on it. Where the button would hardly show on the
  card, in light or dark, it stays `plain`: the card's two colours swapped.
- **A card that invites** (SDK 1.299): a page marks a card with `tinted: true` and
  it stands on a soft tint of your main colour, with its fields on white.
- **Joined tabs** (SDK 1.295): `components.tab: segmented` puts all tabs on one
  soft ground with the open one raised on it.
- **Heavier type** (SDK 1.257): `headingWeight` goes to 900 and `labelWeight`
  to 800, from your own files at those weights. `labels` is a face for buttons,
  the menu, tabs and badges alone.
- **A highlighter behind a page's title** (SDK 1.257): `headingMark`, in the
  colour `highlighter`. `marker` runs along the foot of the letters, and in the
  dark it is a thin line under the last row. Set the colour yourself, in
  `theme.colour.overrides.light.highlighter` and the same under `dark`: without
  it the mark is a very pale tint of your colour. Where your letters can't be read on it, the
  whole line is marked, as with `block`. It is for a few words: a title that
  takes more than two lines has none, and is set smaller.
- **Quiet places.** Tables, forms and long text get no thick lines or marks,
  whatever the skin. Put `data-skin-calm` on a part of your own screen that
  should be quiet too, such as one where people mark or read.
- **Menu groups that start open** (SDK 1.297): in `shell.menus`, an entry with
  `"open": true` keeps its group open from the start, beside the one the person
  is in. They can still close it.
- **A large number in its box** (`"stat": "figure"`, SDK 1.297) keeps the text's own colour; `large` takes the brand's.
- **A number in a circle** (`"stat": "circle"`) holds up to three characters.
  A longer one, such as 1,250 or 84.8%, becomes a pill.
- **A font needs a licence.** Put an open font's licence text in `assets/`. For
  a commercial font say who holds the licence and that it covers web use. You
  are responsible for it, and the file is public.
- **Keep words out of a picture behind the form.** In Arabic it is mirrored,
  because the form changes side. Put the words in `signIn.headline`.
- **Files** go directly in `assets/`: svg, png, webp, jpg and woff2.
- **Menu entries** use Whity's ids, such as `contacts` or `document-library`. A
  screen of your plugin is `plugin-<feature id>`. An entry someone has no
  permission for stays hidden.

## Five samples

They are invented brands, in `examples/`. Copy one that is close to yours.

| | [Fernlight Clinic](../../examples/skins/fernlight/skin.ts) | [Comet Juniors](../../examples/plugins/CometSkin/skin/skin.ts) | [Aldermoor Advocates](../../examples/skins/aldermoor/skin.json) |
|---|---|---|---|
| Character | Calm | Loud | Formal |
| Menu | Side, pills | On top, in the brand colour | Side, dark, a thin marker |
| Buttons | Soft fill | Poster | Ruled |
| Tables | A card for each row | Striped | Ledger |
| Sign-in | Picture beside | Picture behind | Letterhead |
| Fonts | Its own, rounded | Its own, heavy | Whity's serif and Naskh |
| Contacts are | Patients | Players | Clients |

Two more show what came with SDK 1.257:
[Quillhouse](../../examples/skins/quillhouse/skin.json) is quiet, with thin
square icons, large light titles and figures between lines.
[Sunnyside Nursery](../../examples/skins/sunnyside/skin.json) is playful, with
two-tone icons on tiles, its own home icon, a marked title and pills.

[Comet](../../examples/plugins/CometSkin/) is a whole plugin that only ships a
brand: a `plugin.json`, an empty class, the skin, and one component of its own
on Home.

## In your own screens

Components from `@whity/ui` and the token classes (`bg-primary`, `text-heading`,
`border-border`) follow the skin by themselves. Where you draw something, such
as a chart or a canvas, read the live values:

```tsx
import { useWhitySkin } from '@whity/plugin-sdk/web';

const skin = useWhitySkin();
skin.colour('primary');        // '#0f766e', right for light or dark now
skin.charts;                   // the chart colours, in order
skin.labelOn(series.colour);   // a readable label for any colour
skin.fonts.body;               // a real font name, for a canvas
```

In PHP, `$ctx->skin()` gives the same for an email or a file you make.

If you keep your own component kit, `bridgeCss` in `@whity/plugin-sdk/skin`
writes your kit's variables from the skin's, so both change together.

For a place no setting covers, a web extension can put its own component on the
sign-in page's panel (`sign-in.aside`) or at the top of Home (`home.hero`):

```tsx
export default defineWebExtension({
  plugin: 'Learnco',
  screens: {},
  slots: [{ slot: 'home.hero', skin: 'learnco.brand', component: NextLesson }],
});
```

It is compiled into your web image. It shows only while your skin is in use, and
if it fails the page goes on without it.

## A product that already has many screens

Say Learnco has 45 screens in its web extension, its own colours, and a theme.
Nothing has to change at once: screens keep working, and each one follows the
skin as far as it uses the tokens.

1. **Make the skin** from the logo or the colour, in the plugin's folder beside
   `web/`. Move what your theme file sets into the skin's `theme`, without its
   `id`, `version` and `name`. The two formats are the same.
2. **Have the plugin ship it**, and put `skin` in `product.json` in place of
   `theme`. Leave the theme in the plugin for one release, so a workspace that
   chose it by hand keeps it.
3. **See what won't follow.** `whity skin check` lists every file in `web/` that
   writes a colour in place, most first. Start at the top.
4. **Replace them by what they mean**, not by what they look like:

   | Instead of | Use |
   |---|---|
   | `bg-blue-600 text-white` on the main button | `<Button>` from `@whity/ui/button` |
   | `text-gray-500` | `text-muted-foreground` |
   | `bg-white`, `border-gray-200` | `bg-card`, `border-border` |
   | your brand colour as a surface | `bg-brand text-brand-foreground` |
   | `#1b5e8c` in a chart | `skin.charts` or `skin.colour('primary')` |
   | your logo at the top of a screen | nothing: the menu shows it |
   | your own font family | nothing, or `font-heading` |

   Colours that mean something of their own, such as a mark on a map, can stay.
5. **Use Whity's components for what repeats**: page header, table, card, empty
   state. These are the parts a skin restyles. A hand-made table keeps its
   lines whatever `components.table` says.
6. **Move the menu names** your plugin sets for Whity's own pages into
   `shell.menus`, and the words into `words`.
7. **Look at each screen** in `whity dev`, in light, dark, Arabic and on a phone.

### Where the files go

| What | In the repository | Which image | Where in it | Address in the browser |
|---|---|---|---|---|
| The skin and its files | `plugin/skin/` | app | `/app/plugins/Learnco/skin/` | `/api/v1/skins/<skin id>/<file>` |
| `product.json` | the top folder | app, and the workers | `/app/product.json` | none |
| Screens | `plugin/web/` | web | compiled in | the app's own |
| Files your screens load | `plugin/web/public/` | web | compiled in | `/plugin-assets/Learnco/<file>` |

- **The skin belongs in the app image, not the web image.** Changing a colour or
  a logo doesn't need the web image to be built again.
- **Don't put the skin's files in `web/public/`.** Those are for your screens,
  through `host.asset()`. A skin names its files as `assets/logo.svg` and Whity
  makes the address, with a mark of the contents in it. Browsers keep the file
  for a year, and a changed file gets a new address.
- **Your proxy needs nothing new** if it already sends `/api/` to the app. The
  addresses need no sign-in, because the sign-in page uses them.
- **Give the workers the same image and `product.json`**, so the whole product
  has one name and one brand.
- `whity check` builds both images this way. Without the `whity` command, two
  lines are enough:

  ```dockerfile
  FROM ghcr.io/whity-org/whity-core:<release>
  COPY plugin/ /app/plugins/Learnco/
  COPY product.json /app/product.json
  ```

  From the release after 0.2.43 you can add a last line, `RUN whity-entrypoint own-plugins`.
  It gives the plugin folder to the app's user while the image is built. Without it every
  new container does that before it answers, which can take a minute on a slow disk.
- **Don't let git ignore your built screens inside `web/`.** The page's styles come from
  the files in your plugin's `web/` folder, and a file that `web/.gitignore` names is
  skipped. The build warns about it.

## Who decides

An administrator can choose another skin for the installation, or none, and a
workspace can choose one for its own look. Both are in **Settings › Branding**. A name, logo or colour that a
workspace set by hand wins over the skin. The menu and its place always come
from the installation's skin.

**Who may replace your brand.** By default every workspace may put its own logo
and name in place of yours. To sell that, put `"plan": { "brand.replace_product": false }` in
`product.json`, and turn it on in the plans that include it (Plans and prices)
or for one workspace. Your logo, name and icon then stay in
the menu, at sign-in, in emails and in the browser tab. The workspace's own logo
still prints on its papers, its colour still applies, and what it had set is
kept and comes back with the feature. **Settings › Branding** says all this.

If a skin is missing or broken, people see Whity's own look and the app's log
has one line starting `[skin]` that says why.

## Not covered yet

Whity's own emails and printed documents, the phone and desktop apps, and the
icon set don't take a skin yet. The plan is in
[50-skins](../design/50-skins.md), section 13.
