# Skins: one file that brands everything

**Status: decided by the owner on 22 December 2026 (WHIT-1722): "Accept all", every question in section 14 as recommended.** The register rows are SK.1–SK.7. The foundation is built: a skin is chosen for an installation or by a workspace. Section 13 says what comes next.

The owner's direction: "accelerate this general use case of plugin devs using whity for everything and applying a skin for their brand", and "the skin system must be smart and versatile to not limit branding".

This widens [30-themes](30-themes.md), which stays in force: a skin **contains** a theme v1 file unchanged and adds the parts of a brand a theme can't hold.

## Summary

- **A skin is one folder:** `skin.json` and the files it names (logos, artwork, fonts). It has an id and a version, and it travels in a plugin.
- **It is still data.** Choices from closed lists, colours, words and files. No CSS, no scripts, no outside addresses. Decision 1 of `VERIFIED-PLUGINS-SECURITY.md` stands.
- **One colour is enough.** From a colour or a logo the builder makes a complete skin that passes every check. Every value can then be overridden.
- **The brand colour is never changed.** It is kept exact, in light and dark, and used where it is safe. Where small text needs a different shade, Whity uses a neighbour and says so.
- **Different shapes, not only different colours.** Component variants, shell layouts, sign-in layouts, own fonts, own artwork, own menu and own words.
- **When data isn't enough, a plugin fills a named place** with a component compiled into the product's build.
- **Same file from TypeScript or PHP**, checked and previewed on the developer's computer before anything is installed.

## 1. What a brand can change today

Read in the code on 22 Dec 2026 at `1be791832`. "Workspace" means the workspace's own settings; "server" means settings only the operator has.

| What people see | Can change | Can't change | Where |
| --- | --- | --- | --- |
| Sign-in | Logo, name, panel colour | The two columns, the panel's message, a picture | `web/components/auth-shell.tsx`, `sign-in-brand-panel.tsx` |
| Sign-up, forgotten password, confirm email, recovery | Light wide logo | Layout; the dark logo is not used | `web/app/register/page.tsx`, `forgot-password`, `verify-email`, `account-recovery` |
| Welcome, first steps | Logo when there is a wide one | Whity's mark shows beside the name without one; a rocket icon | `web/app/welcome/page.tsx`, `onboarding/page.tsx` |
| Shell | Colours, small logo; server can hide menu entries | Sidebar only; order, names and groups; nothing per role | `web/components/sidebar.tsx`, `shell/use-shell-nav.tsx`, `HiddenNavIds.php` |
| Home | Each person arranges their own | A workspace or product start arrangement | `web/app/(protected)/dashboard/page.tsx` |
| Tables, forms, buttons, cards | Colours, corners per family | Their shape and character | `packages/ui/src` |
| Empty lists | Nothing | 31 fixed Whity drawings | `packages/ui/src/empty-state.tsx`, `lottie.tsx` |
| Loading, page not found, errors, offline | Colours in part | No logo or name; the global error is English only | `not-found.tsx`, `global-error.tsx`, `lib/pwa/shared.ts` |
| Icons | Nothing | One set, imported directly in about 88 files | `icon-map.ts` |
| Public pages and forms | Logo, name, theme | One centred column; the dark logo is dropped | `public-shell.tsx`, `app/f/[slug]/page.tsx` |
| Link previews | Name | Always Whity Blue | `lib/share-cards/data.ts` |
| Emails | Name, main colour | Logo (an initial shows), fonts, layout; **a chosen theme is ignored** | `src/Core/Mail/EmailLayout.php`, `EmailBranding.php` |
| Documents | Accent, title face, large print, logo, company lines | Body face, sizes, margins; **an app theme is ignored** | `DocumentThemeTokens.php`, `WhityDocumentPrinter.php` |
| Notifications on a phone | Name, square logo | An Arabic name without a logo gets Whity's icon | `PushBranding.php` |
| Installed web app | Name, icon | White launch screen; a non-Latin name without a logo gets a blank tile | `lib/pwa/shared.ts`, `app-icon/[icon]/route.tsx` |
| Phone app | Colours, square logo, name | Fonts, corners, shell, white splash. App name and icon at build time | whity-mobile `lib/src/branding`, `lib/src/theme` |
| Desktop app | 17 colours, logo, window title, tray | Fonts, corners, app name and icon | whity-desktop `crates/branding`, `src-tauri/src/branding.rs` |
| Words | Per text, at `/admin/translations` | No vocabulary ("contacts" → "patients") in one place | `TranslationRepository.php` |

### Faults found on the way

They exist today, with or without skins.

1. **A theme doesn't reach emails, documents or notifications.** They read only `branding_main_color`. A workspace on a theme with no main colour sends blue emails (`ThemeResolver.php`).
2. **Email buttons always have white text**, unreadable on a light brand colour (`EmailLayout.php`).
3. **A workspace's own wording may never show.** The translations address is public and skips finding the workspace, so its overrides aren't read (`EnforceTenantIsolation.php`, `TranslationsApiHandler.php`). Read in code, not reproduced.
4. **Arabic was drawn in Arial** on computers that have Arial: the Latin faces brought an Arial fallback that came before the Arabic face. Fixed (`web/app/layout.tsx`).
5. **Classes only an installed plugin uses were never built**, because git ignores the `plugins/` folder and the style scan honours that. Fixed (`plugin-web-extensions.mjs`).

## 2. What the theming SDK offers today

| | Today | Missing |
| --- | --- | --- |
| Declare | `getThemes()` returns decoded arrays; or `plugin.json` `themes` | Types, a builder, autocomplete, anything beyond a theme |
| Read, web | Nothing: `useWhityHost()` has user, language, permissions, request, toast, navigation | Colours, mode, fonts, chart colours, brand name |
| Read, server | `themes()->current()`: only what **differs** from Whity's own | Full colours, name, logo, readable label |
| Validate | At load, where a bad theme is dropped with a log line, or `whity-cli plugin:validate` | A check on the developer's computer that says why and how to fix it |
| Preview | The editor in Settings, on a running Whity | Without a running Whity |
| Import | Server addresses `/api/themes/convert` and `/tokens`, for administrators | The same in the developer's tools |
| Test | Nothing | A helper for contrast and missing files |

So a developer had to guess token names from the CSS, copy colours by hand into charts, and find mistakes in the server log.

## 3. The file

`schemas/skin/v1.json` is the contract; the SDK's types are generated from the same source. Only `schemaVersion`, `id`, `version` and `name` are required.

| Key | Holds |
| --- | --- |
| `id`, `version`, `name`, `description`, `author` | Who it is. `name` in English and Arabic |
| `extends` | A base skin's id |
| `brand` | `colour` (exact), `ink` (SDK 1.253), `name`, `logo`, `mark`, each with a light and dark file, and another pair for a language when it has words in it (SDK 1.248) |
| `theme` | A theme v1 body, unchanged: colour, type, shape, density, elevation, motion |
| `fonts` | Own faces: files, scripts, licence |
| `typography` | Face per use and per script; `headingCase`; `headingScale`; `numbers` (SDK 1.253); `labels`, weights to 900, `headingMark` and `textLine` (SDK 1.257) |
| `icons` | Weight, ends, two-tone, a tile or circle behind the menu's, the open page's filled, and own files (SDK 1.257) |
| `components` | One variant for each family |
| `shell` | `layout`, `tone`, and `menus` by role |
| `signIn` | `layout`, `artwork`, `headline`, `message` |
| `art` | The drawing on empty lists |
| `words` | Any text by key, in English and Arabic |

Files sit directly in `assets/`: svg, png, webp, jpg, woff2 and the licence text. An SVG with a script, an outside address or embedded HTML is refused. Files are served from `/api/v1/skins/{id}/{file}`, and only a file the skin names is served.

### Fonts

- **Self-hosted, woff2 only.** No font services, so no visitor's address goes to a third party.
- **The licence is declared.** An open licence needs its text in the folder. A commercial one needs the holder and a statement that web use is covered. Its text stays out of the folder, since files there are public. Whity can't check that it is true; it records who said so.
- **Scripts are declared.** Using a face for Arabic that has no Arabic letters is an error, because the text would silently fall back.
- Latin and Arabic are chosen apart, so a brand face with no Arabic can be paired with a good Arabic one.

## 4. Smart: few inputs, a complete result

`skinFromColour('#ff5a1f', { id, name, personality })` gives a whole skin. `skinFromLogo(svg, …)` finds the colour first. Four personalities (`calm`, `bold`, `formal`, `friendly`) set scheme, corners, variants, shell and sign-in together, so the result looks chosen, not merely recoloured.

`themeFromCssVariables` reads a shadcn-style style sheet; `themeFromDesignTokens` reads W3C design tokens. Both return what was used **and what had no place**.

### Guard rails correct and explain

The rule: **never change the brand colour without saying so, and always keep the real one somewhere.**

| Token | What it is |
| --- | --- |
| `brand` | The exact colour, in both modes. Used on large areas, bars and artwork |
| `ink` | The skin's own near-black, kept dark enough for white text at 7:1 |
| `brand-foreground` | The skin's own choice when it reads; else its ink, black or white, whichever reads better |
| `brand-surface` | The nearest shade on which small text reaches 4.5:1 |
| `link` | The nearest shade that reads as small text on the page |

For example, orange `#ff5a1f` is a fine button with a dark label, and a poor link on white. The button keeps it; the link becomes `#c43d03`. The check prints what changed, in which mode, the contrast it had, the contrast it needed, and how to choose the value yourself.

Three levels: **error** (the skin isn't used), **warning** (works, worth a look), **changed** (Whity adjusted a colour).

## 5. Variants, shells and sign-in

Each variant is drawn once, in `packages/ui/src/skin.css`, keyed on names the kit already gives its parts. A skin picks a name; it never brings the drawing. That's what lets the kit change without breaking a brand.

| Family | Variants |
| --- | --- |
| Button | `filled`, `tonal`, `poster`, `ruled`, `flat`, `bold` |
| Card | `bordered`, `raised`, `tinted`, `ruled`, `outlined` |
| Table | `lines`, `striped`, `cards`, `ledger` |
| Field | `boxed`, `filled`, `underlined`, `soft` |
| Navigation | `tint`, `pill`, `bar`, `underline`, `raised`, `icon` |
| Headline number | `boxed`, `circle`, `large`, `strip` |
| Step | `dots`, `ring`, `pill`, `line` |
| Tab | `line`, `pill`, `boxed` |
| Badge | `tint`, `outlined`, `plain` |
| Avatar | `round`, `square` |
| Page header | `line`, `rule`, `plain` |
| Heading | case `normal` or `upper` (Latin only), scale `standard`, `loud` or `poster` |

- **Shell:** `sidebar`, `topbar`, and `rail` (in the file format, not drawn yet). Tone `page`, `ink` or `brand`. A `focused` layout with no menu exists already for single screens and stays the screen's choice. Phones keep the tab bar in every layout, because people know where it is, with the skin's names for Home, Inbox and Chat.
- **Menus by role:** order, names and which entries come first. The rest is folded under "More" or follows. **A menu never hides something for good and never gives access:** permissions decide that on the server.
- **Sign-in:** `split`, `cover`, `centred`, `letterhead`. The form itself is the same component in all four, so a layout can't lose two-step codes, single sign-on or an error message. Signing up, a forgotten or new password, confirming an email, an invitation, recovery and the welcome page use the same layout (WHIT-1739). In `cover` the picture is mirrored in Arabic, because the form changes side, and on a phone it is a band above the form. So keep words out of the picture and put them in `headline`.
- **Words:** the product's name and vocabulary, by text key. Today a skin changes single texts. A small vocabulary table ("contact" → "patient", with Arabic singular, dual and plural) is milestone 4, since replacing words inside Arabic sentences by machine gives wrong grammar.

### Simple mode

For people who aren't used to software: larger text (17px body, 48px controls), only the skin's own menu entries with the rest one tap away, one main action per screen, and words beside every icon. Text size and calm motion exist per person today. The proposal is a `simple` switch the workspace can set as the start for a role and each person can turn off. Not built.

## 6. The way out when data isn't enough

**Named places filled by a component in the product's build.** A plugin's web extension says:

```ts
slots: [{ slot: 'home.hero', skin: 'comet.juniors', component: NextMatch }]
```

Built: `sign-in.aside` and `home.hero`. Proposed next: `shell.brand`, `empty.<list>`, `public.header`, `public.footer`, `error.page`.

Why this holds across core updates:

1. **Core owns the place, the plugin owns the content.** The component is given the skin, language and direction. It can't reach into the page around it.
2. **Each place's inputs are a contract.** They're in the SDK's types. A change that breaks them gets a new name (`home.hero@2`) and the old one stays for the deprecation time.
3. **An empty place is always complete.** Each has Whity's own version, or nothing. If the component throws, a boundary shows that instead.
4. **A place is never a core control.** A plugin can't replace the form, a menu, a permission check or a confirmation. This keeps the overlay rule of 19 Nov 2026.
5. **It is active only while its skin is.** Two brands in one build don't meet.
6. **It is reviewed code in a build**, not something a publisher sends at run time.

What we say no to: CSS in a skin. It would reach any element, could hide a price or a warning, and would break with every change of markup.

## 7. Who decides what

Order: Whity → installed theme → **skin** (with one base through `extends`) → workspace → person. Objects merge, lists replace. Inheritance is one step, so it's always clear where a value came from.

| | A workspace may change it |
| --- | --- |
| Name, logos | Yes, always. Its own win over the skin's |
| Brand colour | Yes, unless the product locks it |
| Theme adjustments (corners, density) | Yes, unless locked |
| Component variants, sign-in layout and artwork | Yes, by choosing another skin; editing single parts comes with the editor |
| Where the menu stands | Only when the installation allows it (`branding.workspace_menu`, off at first; SK.4). Otherwise the installation's choice, else its skin's |
| What is in the menu, its tone and its order by role | No. The product decides how it works |
| Fonts | From the skin's or Whity's list |
| Words | Yes, at `/admin/translations`; the workspace's text wins |
| Light or dark, text size, contrast, motion | The person. Never the skin |

### How it is chosen

One setting, `branding_skin`, holds a skin's id. Empty is today's look.

| Who | Where |
| --- | --- |
| The product | `"skin": "learnco.brand"` in `product.json` ([Product file](../wiki/Product-File.md)) |
| The people who run the installation | the installation's setting; it wins over the file, and empty turns the skin off |
| A workspace | its own setting, for a skin whose plugin is on there |

- **What was set by hand wins over the skin at the same level or above it.** A logo an administrator uploaded shows instead of the installation's skin's, and a workspace's own shows instead of both. When a workspace chooses its own skin, only what that workspace set wins over it.
- **The product's name stays `site_name`** (PI.3): the texts that say `{product}` never take it from a skin. Without a name set, the menu and page titles show the skin's.
- **A public page shows the skin of the workspace it belongs to**, whoever is looking and wherever they are signed in.
- **A skin that is missing or broken changes nothing.** The page looks as it does without one, and the log has one line that says why.
- **Files are kept by browsers for good.** Their address carries a fingerprint of the bytes, so a changed file is a new address.

## 8. Emails, documents and the other apps

They read the same resolved skin, so a brand is set once.

- **Emails:** logo, brand colour as a band, readable button label, corners. Own fonts don't load in most mail apps, so the skin's nearest system face is used.
- **Documents:** heading and body faces, accent, letterhead from `signIn.layout: letterhead`'s family of choices, logo. A published document keeps the look it was published with (E.44).
- **Notifications, installed web app, link previews:** square mark, brand colour, launch background.
- **Phone and desktop:** colours, corners, fonts from the skin's files, mark. An app's name and store icon stay build-time; the build reads them from the skin.
- **Plugins** get the same values on the server: `$ctx->skin()->colour('primary')`, `labelOn()`, `word()`, `current()`.

Built: the web app and `$ctx->skin()`. Emails and documents come in milestone 3.

## 9. The SDK

Additive in **1.238**. JavaScript in `@whity/plugin-sdk`, PHP in `Whity\Sdk\Skin`.

| Need | Web | PHP |
| --- | --- | --- |
| Write | `defineSkin({…})` with autocomplete | `Skin::make(…)->colour(…)->save($folder)` |
| Start | `skinFromColour`, `skinFromLogo`, `themeFromCssVariables`, `themeFromDesignTokens` | `Skin::from($array)` |
| Check | `validateSkin`, `validateSkinFolder` | `SkinValidator::folder($dir)` |
| Ship | — | `PluginSkinsInterface::getSkins()` |
| Read | `useWhitySkin()`: `colour()`, `charts`, `labelOn()`, `fonts`, `mode`, `radius`, `brandName`, `variants`, `word()` | `$ctx->skin()` |
| Own component kit | `bridgeCss(selector, map)`, `KIT_BRIDGES` | — |
| Fill a place | `slots` in `defineWebExtension` | — |
| Test | `expectGoodSkin(skin)`, `contrastTable(resolved)` | `SkinValidator` in PHPUnit |

For tools, from `@whity/plugin-sdk/skin/node`:

```ts
loadSkin(folder): Promise<Skin>
validateSkinFolder(folder, { baseFolder? }): Promise<SkinReport>
buildSkin(folder, { baseFolder? }): Promise<SkinReport>          // skin.ts → skin.json
previewSkin({ folder, port?, baseFolder? }): Promise<{ url, close }>
formatReport(report): string
// `whity skin make|check|preview|build|words`: the same tools in the product kit's command (1.242)
```

The preview shows sign-in, home, a table, a form, an empty list and the charts, in light, dark, Arabic and phone width, and reloads when a file changes. It is drawn with the kit's real style sheet but simple markup, so it is close to the app, not the app.

**Two engines, one answer.** The skin is compiled in PHP (the app) and TypeScript (checks and preview). Both are tested against one fixture, `tests/fixtures/skin/compiled.json`.

**With nothing to install.** Node won't run TypeScript from `node_modules`, so the `whity` command carries the tools compiled (`packages/cli/scripts/build-skin-tools.mjs`; a test fails when they are out of date). Inside it a `skin.ts` may import `@whity/plugin-sdk/skin` without installing it.

**Names are checked, not guessed (1.242).** Menu ids are a typed list, `MENU_IDS`, and the schema offers them. Text keys aren't a type: Whity has about 15,000 and they differ by release, so `whity skin check` and `whity check` compare them with the release in `product.json`, and `whity skin words` finds one by its words.

## 10. A stable contract

- **The file:** `schemaVersion: 1` stays readable for good. New keys are optional. A new major comes with a converter.
- **Lists only grow.** A variant's name keeps its character; its drawing may be refined. A name may be retired after two SDK minors and at least six months, and then maps to its nearest replacement, never to an error.
- **Token names** used through `colour()` follow the same rule.
- **Checks may get stricter only as warnings** first, and become errors in a new schema version.
- **The SDK stays 1.x**, additive only.

**Theme v1 files keep working unchanged.** They're valid as they are, `getThemes()` stays, and any of them can be placed in a skin's `theme`. A workspace on a theme sees no difference. No table changes: the choice is one setting.

## 11. Proof: three brands

Invented names, wordmarks as text. All three run in the real app. They are samples in `examples/`, so no installation has them.

| | Fernlight Clinic | Comet Juniors | Aldermoor Advocates |
| --- | --- | --- | --- |
| Character | Calm | Loud | Formal |
| Written with | TypeScript | Public SDK only, as a plugin | PHP builder |
| Shell | Sidebar, pills | Bar on top, in orange | Dark sidebar, thin marker |
| Table | Cards | Striped | Ledger |
| Button | Tonal | Poster | Ruled |
| Sign-in | Picture beside | Picture behind | Letterhead |
| Own fonts | Baloo | Lalezar | Whity's serif and Naskh |
| Contacts are | Patients | Players | Clients |

**Comet, as a plugin developer would write it:** 63 lines for the brand, 37 for its own Home panel, 8 to register it, an 11-line `plugin.json` and an empty PHP class. No CSS. What was awkward:

1. **Four empty PHP methods** for a plugin that only ships a brand. Fixed: `plugin.json` names the skin folder, as it can a theme.
2. **Menu ids and text keys had to be found by reading core.** Fixed in 1.242: menu ids are typed, and `whity skin words` finds a text's key.
3. **Words are one by one.** "Players" as a title doesn't change "Customers" in the tabs beside it. This is why vocabulary is its own milestone.
4. **A canvas can't read CSS variables**, so the first version of `skin.fonts` was useless there. It now hands out real family names, once loaded.
5. **Artwork in the page background and words over it can collide**, and nothing warns. The preview is the only check.

What isn't built yet: `rail`, simple mode, vocabulary, emails, documents, icons, avatars (they keep Whity's shapes and colours), the phone and desktop apps, and an editor. The offline page follows the skin (WHIT-1754): the service worker keeps the skin's logo, drawing and own fonts for it. A font from Whity's catalogue isn't there offline, so the device's font stands in.

## 12. Safety

- A skin is checked when it loads. The browser checks variants, addresses and words again before use.
- Text is never treated as HTML. Colours and family names are matched against patterns before they reach a style sheet.
- Artwork is shown as an image, so a script inside an SVG can't run even if a check missed it.
- "Built on Whity" follows the plan, as today. A skin can't remove it.
- A skin can copy another company's look. Store skins go through the store's review; a plugin in someone's own build is their responsibility.

## 13. Milestones, most valuable first

| | What | Why now |
| --- | --- | --- |
| 1a | **The foundation (built):** a skin chosen for the installation and by a workspace, logos, fonts, variants, two shells, four sign-in layouts, menus, `plugin.json` skins, SDK 1.238 | Everything else stands on it |
| 1b | **Every page (built):** sign-up, forgotten password, confirm email, invitation, recovery, welcome, not found and error pages; a picker in Settings. In the same release as 1a | A brand that stops at the sign-in page isn't one |
| 2 | **Developer tools (SDK 1.242, built):** `whity skin`, checked menu ids and text keys, a skin in `whity new`, and the guide, [Brand your product](../wiki/Brand-Your-Product.md) | What plugin developers wait for |
| 3 | **Emails, documents, notifications, link previews and the installed app follow the skin;** the faults in section 1 | Today the brand stops at the app's edge |
| 4 | **Vocabulary,** English and Arabic with grammar, and workspace wording fixed | "Patients", everywhere |
| 5 | **More places to fill** and the kit bridge for common libraries | For products that need more |
| 6 | **Simple mode** | A wider audience |
| 7 | **Phone and desktop** read the skin | After the server answer is stable |
| 8 | **Skin editor in Settings:** start from a logo, publish | For people who don't write code |
| 9 | **Icon sets, avatars, own drawings per list, `rail`** | Polish |

## 14. Decisions (answered 22 December 2026: Accept all)

| # | Question | Decided, as recommended |
| --- | --- | --- |
| 1 | Do skins replace "tokens-only themes" as the direction, with themes kept inside them? | **Yes.** Still data only, no CSS |
| 2 | Are own fonts allowed, with a declared licence and the publisher responsible? | **Yes**, self-hosted only |
| 3 | May a product's build fill named places with its own component? | **Yes**, from a build only, never from the store at run time |
| 4 | May a workspace change the product's shell and menu? | **No.** Name, logo, colour and words, yes. **Changed 1 January 2027 (SK.4):** it may choose where the menu stands, when the installation allows it; what is in the menu stays the product's |
| 5 | Is all of this free in core, as the theme system is? | **Yes.** Removing "Built on Whity" stays with the plan |
| 6 | Weight 700 is never used in Whity. May a brand's own heading font use its own weights? | **Yes**, for the skin's own fonts in headings only |
| 7 | Build milestones 1 and 2 first, together? | **Yes** |
