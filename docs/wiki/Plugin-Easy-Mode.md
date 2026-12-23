# Easy mode for plugins (SDK 1.252)

Easy mode is Whity with large text and a few big buttons, one thing at a time. A person chooses it for themselves. A plugin that does nothing still works in it: its screens open in easy mode's frame, with larger text and controls and a line that says it is the full page.

A plugin can add three things: big actions on easy mode's Home, what is next for the person, and easy versions of its own screens.

## Home

Implement `Whity\Sdk\Contribute\PluginEasyModeInterface`:

```php
public function getEasyMode(): array
{
    return [
        'actions' => [[
            'id' => 'courses',
            'label' => ['en' => 'Open my courses', 'ar' => 'فتح دوراتي'],
            'line' => ['en' => 'Lessons and homework', 'ar' => 'الدروس والواجبات'],
            'icon' => 'book',
            'permission' => 'learnco_courses:read',
            'screen' => 'learnco-courses',
        ]],
        'next' => ['source' => '/api/learnco-courses/easy-next', 'permission' => 'learnco_courses:read'],
        'startsEasy' => ['Learnco teacher'],
    ];
}
```

| Part | What it does |
| --- | --- |
| `actions` | Up to four big buttons, each opening one of the plugin's own screens, or an address under it with `path`. Only people with the permission see them. Home has four places: core's own come first, and where core has enough to fill them, two are for plugins, in load order |
| `next` | One GET route of the plugin, under that permission, that says what is next for the person asking |
| `startsEasy` | Names of the plugin's own roles whose people start in easy mode, while neither they, their workspace nor the installation chose |
| `own` | `true` when the plugin brings an easy mode of its own. See below |

A bad part is left out alone, with the reason in the log, and the plugin keeps loading.

### What is next

Home shows one thing with one filled button. The route answers a few rows, already in the person's language:

```json
{"data": [{
  "id": "homework-12",
  "title": "Homework is waiting",
  "line": "Grade 4, 12 answers",
  "action": "See the homework",
  "path": "/admin/x/learnco-courses/12",
  "kind": "waiting",
  "at": "2026-12-23T09:00:00Z"
}]}
```

| `kind` | Use it for |
| --- | --- |
| `waiting` | Somebody waits for this person's answer |
| `soon` | It starts within the hour. Rows outside it are not shown yet |
| `unanswered` | A message or a question nobody answered |
| `unfinished` | Something the person started |

Home takes the first kind that has something, and in it the oldest, core's own rows included. `path` is an address in the app and starts with one `/`. A route that fails, or takes longer than three seconds, is left out.

## Easy versions of screens

In the plugin's [web extension](Plugin-Web-Extensions.md), list them under the same feature id:

```tsx
import { defineWebExtension, useWhityHost } from '@whity/plugin-sdk/web';
import { EasyButton, EasyButtons, EasyChoices, EasyPage } from '@whity/ui/easy';

function EasyCourses() {
  const host = useWhityHost();
  return (
    <EasyPage title={host.text({ en: 'Which course?', ar: 'أي دورة؟' })} wide>
      <EasyChoices label="Courses" choices={[{ key: '12', title: 'Grade 4', href: host.href('12') }]} />
      <EasyButtons>
        <EasyButton label={host.text({ en: 'See everything', ar: 'عرض الكل' })} href={host.href('?whole=1')} />
      </EasyButtons>
    </EasyPage>
  );
}

export default defineWebExtension({
  plugin: 'LearncoCourses',
  screens: { 'learnco-courses': CoursesScreen },
  easyScreens: { 'learnco-courses': EasyCourses },
});
```

- The address stays the same, so links and bookmarks work in both. `?whole=1` shows the ordinary screen.
- `@whity/ui/easy` has what core's own easy screens use: `EasyPage`, `EasyChoices`, `EasyButtons` and `EasyButton`, `EasyCard`, `EasyFacts`, `EasyNote`, `EasyProblem`, `EasyText`, `EasyBack`, `EasyDone` with Undo, `EasyLoading` and `EasyFailed`. They bring the sizes, the focus on the title and cards of one size.
- Have one filled button (`main`) on a page. Before something that can't be undone, that is the safe one.
- For small changes in an ordinary screen, read `useWhityHost().easy`.
- `<ScreenLayout focus />` keeps core's bar in easy mode, with Home and Leave easy mode, so don't draw your own.

## Light and dark

`useWhityHost().theme` has `mode` (what shows), `preference` (`light`, `dark` or `system`) and `set(preference)`, which changes it at once, without a reload. It is the person's own setting, so call `set` only when they press something that says so.

## A person's mode on the server

```php
$easyMode = \Whity\app(\Whity\Sdk\Easy\EasyMode::class); // null before SDK 1.252
$easyMode?->of($profileId);                              // 'easy' or 'full'
$easyMode?->adopt($profileId, 'easy', dontAskAgain: true);
```

`adopt()` hands over an answer the person already gave your plugin, and with `dontAskAgain` that they asked not to be asked at sign-in. It is kept only when they have no answer in core yet. The call runs in a workspace, and the person must be in it. In tests use `Whity\Sdk\Testing\FakeEasyMode`.

## A product with an easy mode of its own

Say `'own' => true` first. In a workspace where the plugin is on, core then asks nothing after sign-in, never shows its easy frame and leaves Easy or Full out of My settings. What a person chose still holds in their other workspaces.

Moving to core's easy mode is four steps, each safe alone:

1. Hand over people's answers with `adopt()`.
2. Declare `actions`, `next` and `startsEasy`.
3. List your easy screens under `easyScreens`.
4. Remove your own bar, switch and question together with `own`.
