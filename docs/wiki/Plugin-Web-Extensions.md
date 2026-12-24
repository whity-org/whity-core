# Plugin web extensions

A plugin that runs PHP on your server can also ship its own React screens. They are compiled into the web app with it and render inside Whity's shell, so they get the sidebar, Ctrl+K, the phone layout, Arabic, dark mode and Larger text like any built-in page. When Whity releases a new core, rebuilding the web app on the new tag brings every new shell feature to the plugin's screens, with no change to the plugin.

Use blocks (`Plugin-UI-Blocks.md`) when they can draw the screen. Reach for an extension when they can't: an editor, a print layout, a scanner, a grid with its own interactions.

## Who can use it

Only plugins an operator installs for the whole deployment, the same plugins whose PHP already runs on the server. The extension is compiled in at build time; nothing is fetched or run in the browser that wasn't in the image. A workspace can't add one. This keeps decision 1 of `docs/design/VERIFIED-PLUGINS-SECURITY.md`: no publisher's JavaScript is loaded at run time.

## The files

```
plugins/Learnco/
  LearncoPlugin.php                 getFrontendFeatures() declares the feature
  web/
    whity-web-extension.tsx       default-exports defineWebExtension({...})
    screens/…                     the plugin's own components
```

The reference is `plugins/DemoCatalog/web/whity-web-extension.tsx`.

### 1. Declare the feature in PHP

```php
public function getFrontendFeatures(): array
{
    return [[
        'id' => 'learnco-exams',
        'label' => ['en' => 'Exams', 'ar' => 'الامتحانات'],
        'icon' => 'file-certificate',
        'group' => 'assessment',
        'order' => 40,
        'screen' => 'custom',
        'requiredPermission' => 'learnco_exams:read',
    ]];
}
```

The server still decides who sees it. A person without `learnco_exams:read` never gets the feature, so the screen never renders for them.

### 2. Write the extension

```tsx
import { defineWebExtension, useWhityHost, type WebExtensionScreenProps } from '@whity/plugin-sdk/web';
import { PageHeader } from '@whity/ui/page-header';

function ExamsScreen({ feature }: WebExtensionScreenProps) {
  const host = useWhityHost();
  const [examId, view] = host.path; // /admin/x/learnco-exams/12/print → ['12', 'print']
  // …
  return <PageHeader title={feature.label} />;
}

export default defineWebExtension({
  plugin: 'Learnco',
  screens: { 'learnco-exams': ExamsScreen },
});
```

## What the host gives a screen

`useWhityHost()` returns:

| Field | What it is |
| --- | --- |
| `user` | `{ id, email, displayName, workspaceId }`, or null while signing in |
| `language`, `direction` | The reading language (`en`, `ar`) and `ltr` or `rtl` |
| `dateLocale` | The locale to write dates in: `new Intl.DateTimeFormat(host.dateLocale, …)`. The reading language with the workspace's Arabic month names, Western digits, and the day first in English (SDK 1.262) |
| `can(permission)` | Whether the person holds it. The server checks every request anyway |
| `request(path, init)` | `fetch` on the app's origin with the person's session; never throws on a status |
| `toast(message, tone)` | A toast: `success`, `error`, `warning` or `info` |
| `text(value)` | A `{ en, ar }` value in the reading language |
| `easy` | Whether the person uses easy mode here (SDK 1.252). An easy screen of its own goes in `easyScreens`: [Plugin-Easy-Mode](Plugin-Easy-Mode.md) |
| `theme` | `mode`, `preference` and `set(preference)`: light or dark, changed at once without a reload (SDK 1.252) |
| `basePath`, `path` | `/admin/x/<feature id>` and the decoded segments after it |
| `pathname` | The app address showing now. On a screen it starts with `basePath`; an overlay sees every page's |
| `search` | The address's query as `URLSearchParams`; change it with `navigate('?course=12')` |
| `job(id)` | Starts a job of the extension's `jobs`; `done()` ends it (see Jobs) |
| `navigate(to)`, `href(to)` | Go to, or link to, a path relative to `basePath` (`'12'`, `''`), or an app address (`'/inbox'`) |

## Ctrl+K actions

An extension can add rows to Ctrl+K's Actions, such as "New exam". Like core's actions they only open a page; they create nothing by themselves.

```tsx
export default defineWebExtension({
  plugin: 'Learnco',
  screens: { 'learnco-exams': ExamsScreen },
  actions: [
    {
      id: 'new-exam',
      feature: 'learnco-exams',
      label: { en: 'New exam', ar: 'امتحان جديد' },
      keywords: ['create', 'test'],
      to: 'new',                       // /admin/x/learnco-exams/new
      permission: 'learnco_exams:write', // optional
      icon: 'file-plus',
    },
  ],
});
```

A row shows only for people who have its feature (the server's permission-filtered list) and, when it names one, its permission. Its label needs both English and Arabic, and it answers to the words of both.

## Jobs

An operator can compare two looks on real people. Name the few jobs that matter in your product, and the result says how often each is finished and how long it usually takes with each look. Totals only: nothing says who, or what they worked on. Outside a comparison nothing is sent.

```tsx
export default defineWebExtension({
  plugin: 'Learnco',
  screens: { 'learnco-exams': ExamsScreen },
  jobs: [{ id: 'write-question', label: { en: 'Writing a question', ar: 'كتابة سؤال' } }],
});

// In the screen: it starts with the first word, and ends when the question is saved.
const saved = useWhityJob('write-question', text !== '');
await save();
saved();
```

On a screen that shows one record after another, give the record's id instead of true or false: `useWhityJob('mark-sheet', sheet?.id ?? null)`.

## Overlays (tours)

An overlay is shown over every page of the app, core pages included, such as a guided tour's step card. It is mounted once in the shell, beside the page: it can point at what a page shows, but it never changes or replaces a core component.

```tsx
export default defineWebExtension({
  plugin: 'Learnco',
  screens: { 'learnco-guide': GuideScreen },
  overlays: [
    {
      id: 'tours',
      feature: 'learnco-guide',          // mounts only for people who have it
      component: TourCard,              // reads host.pathname to pick its step
      permission: 'learnco_guide:view', // optional
    },
  ],
});
```

- It gets the same `useWhityHost()` a screen gets, with its feature's `basePath`, and `pathname` for whichever page is showing.
- It renders nothing until it has something to show, and never blocks the page: a step card sits beside what it points at, with a way to close it.
- Point at elements by what the page already marks (`data-testid`, headings, labels). Those can change between core releases, so a step that can't find its element should skip itself, not fail.
- It hides for printing and on a screen in focus mode, with the rest of the shell.
- If it throws, the host drops it and the page carries on.

### After sign-in

Don't open a question or a tour by yourself when somebody has just signed in: a splash screen or another plugin may want the same moment. Take a place in the queue (SDK 1.254), from the overlay's first render:

```tsx
import { useAfterSignIn } from '@whity/plugin-sdk/web';

function LevelQuestion() {
  const level = useMyLevel(); // undefined while loading, null when never answered
  const place = useAfterSignIn({ id: 'level', kind: 'setup', wants: level === undefined ? null : level === null });
  if (!place.active) return null;
  return <LevelDialog onClose={place.done} />;
}
```

- `kind` is `setup` for a question you need answered, or `tour`. Core's own short question goes first, then one of: a `setup`, a splash screen, a `tour`.
- `wants` is `null` while you don't know yet. After 3 seconds, or once the person starts to click or type, nothing opens.
- It opens once for each sign-in, on the home page only: never on a reload, nor over a link somebody followed. If another one took the moment, ask again at the next sign-in.

## Tabs and links on core records

A plugin can add a tab to a core record page, after core's own tabs, or a link on a core record, beside core's own buttons. It adds; it never replaces or reorders what core shows.

| `record` | Where it shows |
| --- | --- |
| `meeting` | A formal meeting, `/calendar/meetings/<id>`: tabs after Agenda, Attendance and Decisions; links in the facts row |
| `meeting-body` | A committee or board's card on `/calendar/meetings/bodies`: links beside "See its meetings" |

```tsx
export default defineWebExtension({
  plugin: 'Learnco',
  screens: { 'learnco-meetings': MinutesScreen },
  recordTabs: [
    {
      id: 'minutes',
      feature: 'learnco-meetings',
      record: 'meeting',
      label: { en: 'Minutes', ar: 'المحضر' },
      component: MinutesTab,             // gets { feature, recordId }
      permission: 'learnco_minutes:view', // optional
    },
  ],
  recordLinks: [
    {
      id: 'members',
      feature: 'learnco-meetings',
      record: 'meeting-body',
      label: { en: 'Members', ar: 'الأعضاء' },
      to: 'committees/{id}',             // /admin/x/learnco-meetings/committees/12
      icon: 'users',
    },
  ],
});
```

- Each shows only for people who have its feature and, when it names one, its permission.
- A tab gets the same `useWhityHost()` as a screen, with its feature's `basePath`, plus the record's id. If it throws, the host drops it and the page carries on.
- More record pages join the list as plugins need them.

## Layout, focus and printing

A screen sits in the content area at the reading width, under the top bar and
beside the sidebar. Render `ScreenLayout` anywhere in it to change that:

```tsx
import { ScreenLayout } from '@whity/plugin-sdk/web';

<ScreenLayout width="full" />   // the whole width, like the calendar
<ScreenLayout focus />          // no sidebar, top bar, banners or phone tab bar
```

It is a hidden marker the shell's CSS reads, so it follows what is on the
page: put it in the compose sub-page only and the list keeps the menu. A
focus screen must give the person its own way back (a Back or Done button). In
easy mode core's bar stays, with Home and Leave easy mode (SDK 1.252).

On a phone the shell keeps a search field above the tab bar and leaves room for
it, so a bar that is `sticky bottom-0` in the page ends above it. A screen with
its own button or bar fixed at the bottom puts `data-phone-dock` on it: search
is then a button in the tab bar while that bar is on the page.

There is one search field on a page, and it is the shell's. `SearchField` and
`DataTable` from `@whity/ui` hand it their search by themselves, so a list page
needs nothing more: don't draw a plain `<input type="search">` for a list. In a
dialog, a sheet or a popover they stay a field. A list with neither calls
`usePageSearch` from `@whity/ui/page-search` with its words and what to do when
they change, and puts `<PageSearchNote />` directly above the list. The words
may come with the person from another page, so `onWords` can be called as soon
as the page opens. A search inside a part of a page takes `inPlace`.

Printing any page hides the shell's chrome and lets the content run across
pages, so a print view only has to call `window.print()`. Hide the screen's
own buttons with Tailwind's `print:hidden`, and use `print:` classes for
anything that should look different on paper.

## Libraries, static files and workers

A screen may import React, Next's client hooks and `@whity/*`, which are the
host's. For anything else (an editor, a PDF reader, a Word writer) give the
plugin's `web/` folder its own `package.json` and `package-lock.json`:

```json
{
  "private": true,
  "dependencies": { "pdfjs-dist": "^5.0.0", "docx": "^9.0.0" },
  "peerDependencies": { "react": "*", "react-dom": "*" }
}
```

The web image build runs `npm ci` there (`plugin-web-extensions.mjs
--install`) without installing peers, so the compiler finds the libraries
beside the plugin's code and they share the host's one React. React,
React DOM, Next and `@whity/*` may appear only under `peerDependencies`;
the build stops if a plugin lists them anywhere else, or has no lockfile.
Locally, run `node web/scripts/plugin-web-extensions.mjs --install` once
after adding a plugin with a package.json.

A library from a private registry (GitHub Packages, for example) goes
through the plugin's own `web/.npmrc`, with the token left as a variable:

```
@acme:registry=https://npm.pkg.github.com
//npm.pkg.github.com/:_authToken=${NODE_AUTH_TOKEN}
```

The web image build gives that variable from the optional BuildKit secret
`plugin_npm_token`, which never lands in an image layer:

```
docker build --secret id=plugin_npm_token,env=PLUGIN_NPM_TOKEN -f web/Dockerfile .
```

For GitHub Packages the token needs `read:packages` on the package's
owner. Locally, export `NODE_AUTH_TOKEN` before `--install`.

Static files (WASM, fonts, images, a prebuilt worker) go in `web/public/`.
The build copies them to `/plugin-assets/<Plugin>/`, and a screen links them
with `host.asset('scan/zbar.wasm')`. A worker written as code needs no copy:
`new Worker(new URL('./scan.worker.ts', import.meta.url))` is bundled, and so
is a library's worker, such as
`new URL('pdfjs-dist/build/pdf.worker.min.mjs', import.meta.url)`.

## Addresses

A screen owns every address under its feature: `/admin/x/learnco-exams`, `/admin/x/learnco-exams/12`, `/admin/x/learnco-exams/12/print`. Each one can be linked, bookmarked and reloaded. Drive the view from `host.path` rather than local state.

`host.navigate()` and `host.href()` take `'12'` or `'./12/print'` (under the feature), `'/admin/x/other'` (as written), or `'?tab=marks'`, which changes only the query of the page the screen is on.

## Rules

- **Import only packages**: `react`, `@whity/ui`, `@whity/features`, `@whity/plugin-sdk` and your own files. Never the app's own modules (`@/…`): a test fails if you do, and the app's internals change without notice.
- **Use the design system.** `@whity/ui` components and tokens, never raw colours; 15px text, 40px controls, one filled main button per view, logical CSS properties, every string in English and Arabic (`CLAUDE.md`, `docs/design/00-decision-register.md`).
- **One feature id, one plugin.** Two plugins claiming the same id fail the build.
- **Styles.** The app's Tailwind scans `plugins/*/web`, so any utility class you use is built. Use tokens, never palette colours.

## How it is built

`web/scripts/plugin-web-extensions.mjs` runs before every build and dev server. It finds `plugins/*/web/whity-web-extension.tsx` and writes `web/lib/generated/plugin-web-extensions.tsx`, which the app shell renders. The file is checked in with this repository's own plugins; `npm run extensions:check --workspace web` says whether it is current.

The web image copies each plugin's `web/` folder and nothing else of it (`web/Dockerfile`, `web/Dockerfile.dockerignore`). A product build drops its plugins into `plugins/` and builds the image as usual:

```bash
cp -r ../learnco-whity-plugin plugins/Learnco
docker build -f web/Dockerfile -t learnco-web:0.2.36 .
```

Run that in CI on every core release and a core update becomes a product update.
