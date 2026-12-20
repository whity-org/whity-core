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
| `can(permission)` | Whether the person holds it. The server checks every request anyway |
| `request(path, init)` | `fetch` on the app's origin with the person's session; never throws on a status |
| `toast(message, tone)` | A toast: `success`, `error`, `warning` or `info` |
| `text(value)` | A `{ en, ar }` value in the reading language |
| `basePath`, `path` | `/admin/x/<feature id>` and the decoded segments after it |
| `search` | The address's query as `URLSearchParams`; change it with `navigate('?course=12')` |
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
focus screen must give the person its own way back (a Back or Done button).

Printing any page hides the shell's chrome and lets the content run across
pages, so a print view only has to call `window.print()`. Hide the screen's
own buttons with Tailwind's `print:hidden`, and use `print:` classes for
anything that should look different on paper.

## Addresses

A screen owns every address under its feature: `/admin/x/learnco-exams`, `/admin/x/learnco-exams/12`, `/admin/x/learnco-exams/12/print`. Each one can be linked, bookmarked and reloaded. Drive the view from `host.path` rather than local state.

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
