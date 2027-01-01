# Plugin UI Blocks (Server-Driven UI)

**Status:** shipped — SDK **v1.8**. SP1 (display) + SP2 (data-bound) + SP3 (interactive) are merged.

A plugin describes an admin screen ONCE as a platform-neutral tree of semantic **blocks**.
The host validates the tree and serves it; each platform has its own **renderer** that
maps the blocks to native widgets. The web renderer ships today; mobile (Flutter) and
desktop renderers consume the *same* contract unchanged. This is the "declare once,
render on every platform" model — a PHP-only plugin author never writes per-platform UI.

This page is the canonical reference for the block contract. The authoritative,
machine-enforced source of truth is the SDK:

- **`sdk/src/Frontend/Blocks/BlockContract.php`** — the block-type whitelist, each type's
  prop rules, and the structural caps.
- **`sdk/src/Frontend/Blocks/BlockValidator.php`** — the pure validator (`validate(array $tree): array{ok, errors}`).
- **`web/components/plugin/blocks/block-renderer.tsx`** + `form-context.tsx` +
  **`web/lib/use-plugin-data.ts`** — the reference web renderer (the model a new renderer follows).
- **`web/lib/plugin-features.ts`** — the TypeScript mirror of the contract.
- **`plugins/UiKitShowcase/`** — a sanctioned example plugin that renders EVERY block type
  live beside the PHP that declares it. As an admin, open `/admin/x/ui-kit-reference`.

---

## How a plugin declares a blocks screen

A plugin's `getFrontendFeatures()` returns one or more feature descriptors. A `screen: 'blocks'`
feature carries a `blocks` tree:

```php
public function getFrontendFeatures(): array
{
    return [[
        'id'                 => 'my-dashboard',     // kebab-case slug; also the /admin/x/{id} route
        'label'              => 'My Dashboard',     // nav + screen title
        'screen'             => 'blocks',           // selects the block renderer
        'requiredPermission' => 'myplugin:view',    // fail-closed nav/visibility gate
        'group'              => 'plugins',          // optional nav group
        'order'              => 100,                // optional sort order
        'icon'               => 'dashboard',        // optional Tabler icon name
        'blocks'             => [ /* tree of block nodes */ ],
    ]];
}
```

The host validates `blocks` against the SDK whitelist before serving; an invalid tree
drops the feature (logged, never a 500) — the same fail-closed posture as every other
screen kind.

## How blocks reach a renderer

- `GET /api/v1/frontend/features` → `{ "data": PluginFeature[] }`, **permission-filtered**
  for the caller. Each feature:
  `{ id, plugin, label, icon, group, order, screen, blocks?, resource?, action?, requiredPermission, capabilities }`.
  `blocks` is present when `screen === 'blocks'`.
- The host **re-validates** the tree at serve time (defence in depth) and **version-rewrites**
  every data-bound/interactive endpoint to its reachable `/api/v1/...` form (see below), so a
  renderer fetches/submits endpoints **verbatim**.
- `GET /api/v1/me/capabilities` → `{ "data": { "permissions": string[] } }` — the caller's
  permission slugs, used to gate interactive controls.

## The block node

```
{ "type": "<whitelisted type>", ...semanticProps, "children"?: Block[] }
```

- **Semantic props only.** `variant`, `level`, `tone`, `trend`, `align`, `columns` — never
  CSS classes, hex/RGB colors, or pixel values. The renderer maps semantics to its
  platform's design tokens/widgets.
- **Containers** carry `children`; **leaves** do not.
- **Structural caps:** max depth **32**, max total nodes **500**.

### Renderer rules (every platform must honor)

- **Defensive:** an unknown `type`, a missing required prop, or an out-of-set enum →
  a quiet inline "unsupported block" placeholder. A renderer NEVER throws on a malformed tree.
- **No injection:** every plugin-supplied string renders as TEXT only — never interpreted
  as markup/HTML/code.
- **Internal targets only:** `button.href` and all data/interactive endpoints are
  relative paths (`/...`); a non-relative target is inert.
- **Fail-closed RBAC:** permission gating is a UI hint; the server is always the authority.

---

## Display blocks (SP1) — static, inline data

**Containers** (carry `children`):

| type | props |
|---|---|
| `section` | `title?` |
| `card` | `title?`, `description?`, `featured?` (SDK 1.295), `tinted?` (SDK 1.299) |
| `grid` | `columns: 1\|2\|3\|4` (responsive) |
| `row` | `align?: start\|center\|end\|between` (horizontal) |
| `tabs` | — (children must be `tab`) |
| `tab` | `label` (only valid directly under `tabs`) |

**Leaves:**

| type | props |
|---|---|
| `divider` | — |
| `heading` | `level: 1\|2\|3\|4`, `text` |
| `text` | `value`, `tone?: default\|muted` |
| `alert` | `variant: info\|success\|warning\|danger`, `title?`, `body` |
| `badge` | `variant: neutral\|info\|success\|warning\|danger`, `label` |
| `stat` | `label`, `value`, `hint?`, `trend?: up\|down\|flat`, `featured?` (SDK 1.295) |
| `keyValue` | `items: { label, value }[]` |
| `list` | `ordered?: bool`, `items: string[]` |
| `table` | `columns: { key, label }[]`, `rows: Record<string,string>[]` (static) |
| `button` | `label`, `href` (relative, starts `/`), `variant?: primary\|secondary\|outline\|ghost\|destructive`, `wide?` (SDK 1.299) |
| `search` (SDK 1.299) | `name`, `label`, `placeholder?`, `href?` (relative, starts `/`). With `href`, opens that page with `?name=` and the words; without it, filters this page through the other blocks' `params` |
| `icon` | `name` (Tabler icon kebab-name), `tone?: default\|muted` |
| `code` | `language?`, `content` (monospace, non-executed) |

## Data-bound blocks (SP2) — fetch their own data

Each declares a `source`: a relative API path the host has **already version-rewritten** to
`/api/v1/...`. The renderer fetches it with the caller's session; the response envelope is
`{ "data": ... }`. Render the state machine: **loading → error (with retry) → empty (uses
`emptyText`) → ready**. Values are stringified and rendered as text.

| type | props | reads | renders |
|---|---|---|---|
| `dataTable` | `source`, `columns: { key, label }[]`, `emptyText?` | `{ data: Row[] }` | a table; cell = `String(row[col.key])` |
| `dataStat` | `source`, `label`, `valueField`, `hintField?`, `trendField?`, `emptyText?`, `featured?` (SDK 1.295) | `{ data: Object }` | a metric tile; value = `String(obj[valueField])` |
| `dataList` | `source`, `itemField`, `ordered?`, `emptyText?`, and for rows (SDK 1.296) `codeField?`, `statusField?`, `toneField?`, `detailFields?`, `rowActions?` | `{ data: Row[] }` | a list; item = `String(row[itemField])`. With a code, a status, details or buttons each item is a compact row: code, title and badge on one line, details under it, buttons at the end. `toneField` holds `neutral`, `info`, `success`, `warning` or `danger`. The offline desktop host shows the titles only |
| `stages` (SDK 1.297) | `source`, `labelField`, `valueField`, `hintField?`, `statusField?`, `toneField?`, `emptyText?` | `{ data: Row[] }` | the stages work goes through, in the payload's order: each numbered, with an arrow to the next. Side by side where there is room for up to eight, otherwise one under the other; the row runs from the right in Arabic. `toneField` (as in `dataList`) colours the word of `statusField`; without a word it does nothing. The offline desktop host doesn't draw it |

A non-ok response, a body that is not the `{data}` envelope, or a thrown fetch → **error**;
an empty collection / missing metric → **empty**.

**Host guarantee:** the host confirms every `source` is a `GET` route the *same plugin*
registered, then versions it. A plugin cannot bind a block to another plugin's or a core
endpoint (fail-closed); the route's own RBAC + tenant isolation still apply at request time.

### Selectors and cascading filters (WC-532 A7, #2861)

A `selector` is a dropdown filled from its own owned `source`. Its chosen `valueField` is
published under its `name`, and every data-bound block reads it through `params`:
`[{ "param": "term", "from": "term" }]` appends `?term=<value>` to that block's `source`
(URL-encoded). Only these whitelisted query params interpolate; the base `source` is still
ownership-checked and versioned like any other.

| prop | meaning |
|---|---|
| `name`, `label`, `source`, `valueField`, `labelField`, `placeholder?` | as before |
| `params?` | the same `{param, from}` list the data-bound blocks take, so a selector can be filtered by another (term → faculty → programme). A selector may not read its own `name`. |
| `defaultField?` | a row field whose truthy value (`true`, `1`, `"1"`, `"true"`) marks the option chosen before any click, e.g. `is_current` |
| `default?` | a fixed default value instead; applied only when the options include it. Not with `defaultField`. |
| `syncToUrl?` | default `true` on feature screens: keep the value in a query param named after the selector |
| `allowAll?` | add an "All" option (the host's words, in the reader's language) that clears the filter |

```json
[
  { "type": "selector", "name": "term", "label": "Term", "source": "/api/x/terms",
    "valueField": "id", "labelField": "name", "defaultField": "is_current" },
  { "type": "selector", "name": "faculty", "label": "Faculty", "source": "/api/x/faculties",
    "valueField": "id", "labelField": "name", "allowAll": true,
    "params": [{ "param": "term", "from": "term" }] },
  { "type": "dataTable", "source": "/api/x/courses", "columns": [{ "key": "title", "label": "Course" }],
    "params": [{ "param": "faculty", "from": "faculty" }] }
]
```

**Cascade.** When a person picks a different value in a selector, every selector whose
`params` read it, directly or through another selector, is cleared, so its default can apply
again to the new options. A default or a value read from the URL does not clear anything.

**Defaults.** A default applies once the options for the selector's *current* source have
loaded and nothing has been chosen yet. "All" counts as a choice.

**The URL.** On `/admin/x/{screen}` and its record pages, each selector with `syncToUrl` not
`false` mirrors its value to `?{name}=<value>` (with `history.replaceState`, so filters do not
fill Back), and the screen reads those params on load: `/admin/x/{screen}?term=2026-1&faculty=12`
opens already filtered, and the first fetches carry the values. An empty param (`?faculty=`)
means "All"; an absent one means nothing chosen. Other query params are left alone. A row
action's `href` can therefore open another screen pre-filtered:
`{ "label": "Courses", "href": "/admin/x/courses?faculty={id}" }`. Dashboard widgets and setup
steps never touch the URL.

### Live data: `liveTopic`, `refreshSeconds` and how old the data is (SDK 1.223, #2862)

A screen left open all day (an exam board during the exam period, an intake desk) should not
show numbers that went stale without saying so. Every data-bound **display** block (`dataTable`,
`dataStat`, `dataList`, `stages`, `chart`, `timeline`, `inbox`, `flow`) accepts two optional props
(`BlockContract::LIVE_DATA_PROPS`, derived: any later leaf with a required `source` and no
`name` gets them too):

| prop | value | effect |
|---|---|---|
| `liveTopic` | one of **your own** topics, written bare: `results` | when that topic changes, the block fetches its own `source` again, a moment later (nudges arriving together are one fetch) |
| `refreshSeconds` | 60 to 86400 | how often the block fetches again while the live-updates line is **not** open (no hub, a proxy that buffers, a network that dropped it) |

Declare each topic with the permission a person needs to hear it, and say it changed after
the change is saved:

```php
final class ExamBoard implements PluginInterface, Contribute\PluginLiveTopicsInterface
{
    public function getLiveTopics(): array
    {
        return ['results' => 'exam_board:read'];   // the permission of the route the blocks fetch
    }
}

// in the route, job or listener that changed the results:
\Whity\app(PluginContext::class)->for($this)->liveUpdates()->changed('results', $examId);
```

```php
['type' => 'dataStat', 'source' => '/api/exam-board/summary', 'label' => 'Passed',
 'valueField' => 'passed', 'liveTopic' => 'results', 'refreshSeconds' => 300]
```

- **What travels.** The browser hears `{plugin, topic, scope?}` and nothing else. The block then
  fetches its own owned route with the person's session, so the route's permission check and
  workspace isolation decide what they see, exactly as on first load. A `scope` is an id
  (letters, digits, `_ . : -`, up to 64), never words a person wrote.
- **Who hears it.** The hub delivers a nudge only to listening tokens that name its topic. A
  person's token (renewed every five minutes, `GET /api/chat/live`) names a plugin topic only
  when they hold its permission **in the workspace their session is in**, and only where the
  plugin is on. Topics carry the workspace, so a nudge in one workspace never reaches another.
- **Bound to your plugin.** The host serves `liveTopic` qualified with your namespace
  (`exam_board:results`); a block that writes a qualified name itself drops the screen, like a
  foreign `source`. A topic with a bad name or a permission that is neither yours nor core's is
  left out at load with a logged reason; `changed()` on a topic you did not declare throws.
- **A courtesy, never a duty.** Where there is no hub (the queue worker, the command line, a web
  server without Mercure) nothing is sent and blocks find the change on their next refresh.
  While the line is open, a block that follows a topic polls only every ten minutes as a safety
  net; one with `refreshSeconds` and no topic keeps polling at its own pace.
- **Quiet refetch.** A nudge or a poll keeps the numbers on screen until the new ones arrive; if
  that fetch fails the old numbers stay and keep their age. Only the person's own Refresh button
  shows loading.
- **How old it is.** Every data-bound display block shows "Updated 5 minutes ago" (Arabic: "آخر
  تحديث قبل 5 دقائق", Western digits) next to Refresh once its data is older than three
  minutes, whether or not it follows a topic.
- **Not on inputs or editors.** `selector`, `referenceSelect`, `fieldArray` and the container
  `dataRecord` carry neither prop: refetching them under a person's hands would move what they
  are choosing or typing, or remount a form seeded from the record.

## Interactive blocks (SP3) — forms + mutations

A `form` provides state keyed by each descendant input's `name`; a `submitButton` triggers
a POST/PUT of the collected values as JSON to the form's endpoint; an `actionButton` is a
standalone one-click mutation. Inputs and `submitButton` are valid **only inside a `form`**
(at any depth); input `name`s are unique within a form.

| type | props | notes |
|---|---|---|
| `form` | `submit: { method: POST\|PUT, endpoint }`, `requiredPermission?` | container |
| `textInput` | `name`, `label`, `placeholder?`, `required?`, `default?` | |
| `textArea` | `name`, `label`, `rows?`, `required?`, `default?` | |
| `secretField` | `secret`, `label`, `description?` | standalone, not inside a `form`. Write-only: the host stores the value and only says whether one is set. `secret` must be declared in `PluginSecretFieldsInterface` (SDK 1.88). |
| `numberInput` | `name`, `label`, `min?`, `max?`, `step?`, `required?`, `default?` | |
| `select` | `name`, `label`, `options: { value, label }[]`, `required?`, `default?` | |
| `checkbox` | `name`, `label`, `default?: bool` | boolean value |
| `slider` | `name`, `label`, `min`, `max`, `step?`, `default?` | |
| `dateInput` | `name`, `label`, `required?`, `default?` | |
| `fileInput` | `name`, `label`, `accept?`, `required?` | read as TEXT into the JSON property |
| `colorInput` | `name`, `label`, `default?`, `swatches?: string[]` | `#rrggbb`. `swatches` (1.113) are ready colours shown before the free picker, so nobody types a code |
| `timeInput` | `name`, `label`, `step?: 5\|10\|15\|30\|60`, `allowEndOfDay?`, `required?`, `default?` | 1.113. Picked from a list of times; submits `HH:MM` (`24:00` only with `allowEndOfDay`) |
| `weeklyHours` | `name`, `label`, `firstDay?: 1-7`, `required?`, `default?: {weekday, start_time, end_time}[]` | 1.113. A week of opening or working hours: a switch per day, from–to times, "Add a break", "Copy to every open day". Submits the calendar's own rows (ISO weekday 1 Monday … 7 Sunday; a closed day has none), so a plugin passes them straight to `PUT /api/calendar/staff/{id}/hours` |
| `checkboxGroup` | `name`, `label`, `options: { value, label }[]`, `required?`, `default?: string[]` | 1.113. Several choices; submits the ticked values as a list, in the options' order |
| `fieldArray` | `name`, `label`, `itemLabel?`, `addLabel?`, `min?`, `max?`, `default?: {…}[]`, `source?`, `params?`; children are the row's inputs | A repeating group with an "Add" button; submits a list of row objects. `default` (1.113) is the rows it starts with, keyed by the row inputs' names (a checkbox as `'true'`/`'false'`), for a ready list to tick and edit; ignored with `source`, which edits stored rows instead |
| `submitButton` | `label`, `requiredPermission?`, `variant?`, `wide?` | the form's trigger; only inside a `form` |
| `actionButton` | `label`, `action: { method, endpoint }`, `requiredPermission?`, `confirm?`, `variant?`, `wide?` | standalone |

### Help under a field

Since SDK 1.279 every input in a form takes an optional `help`: one line under the field that says what to type or why it is asked.

```php
['type' => 'textInput', 'name' => 'rent', 'label' => ['en' => 'Rent', 'ar' => 'الأجرة'],
    'help' => ['en' => 'For one month, as on the lease.', 'ar' => 'عن شهر واحد، كما في العقد.']],
```

- **Plain text**, or `{en, ar}` like the label, at most 200 characters in each language. It is shown as you write it, never as HTML or Markdown. With a longer one the screen is refused and doesn't show.
- **Read out with the field**, and with the field's error when there is one (`aria-describedby`).
- **Which text goes where:** `help` explains a form field. `hint` on a `stat` is the small line under a number, such as "last 24h". `placeholder` is an example inside an empty box and goes away when someone types, so don't put what they need to know there. `description` on a `secretField` is its help. For something about the whole form, put a `text` block above it.
- `fieldArray` has no `help` of its own; its inputs do.
- An older host shows the form without the line.

On a `screen: 'crud'` form, use `FieldLabel::help()` instead: see [Translatable text](Plugin-Localized-Text.md#explain-a-field).

**Submission & feedback:** POST/PUT a JSON object `{ name: value, … }` to the (versioned)
endpoint. `2xx` → success; `422 { issues: [{ severity, message, item?, column? }] }` →
render the validation report; any other failure → error. (The existing `screen:'action'`
form uses the identical envelope.)

**Write-RBAC (hybrid):** the block declares a `requiredPermission`; the renderer gates the
trigger by the caller's capabilities (web: disabled+tooltip, or hidden for destructive),
AND the endpoint enforces RBAC server-side as the authority. The host additionally requires
the endpoint route's `requiredPermission` to **equal** the block's declared one, and that the
endpoint is a `POST`/`PUT` route the *same plugin* registered — else the feature is dropped
fail-closed. A renderer must never offer an action the backend will reject.

---

## Conditional visibility and caller access (#909)

**Every** block carries an optional `visibleWhen`. It names exactly one subject and how to
test it:

| subject | reads | test |
|---|---|---|
| `field` | a sibling input in the same `form` | `equals` or `in` |
| `from` | the master-detail context — `{recordId}.{field}`, or a bare `selector` name | `equals` or `in` |
| `access` | an `accessGate` id — the **host's** answer about the caller | `equals: true\|false` |

**Facts fail open, authority fails closed.** A `field`/`from` reference that does not resolve
leaves the block visible, so content is never permanently hidden by a missing context. An
`access` answer that has not arrived, or that names a gate nothing declared, **hides** the
block whichever polarity it asked for — a control drawn before its permission is known is a
control drawn for somebody who may not have it.

### `accessGate` — one question about the caller, two renderings

| type | props | notes |
|---|---|---|
| `accessGate` | `id`, `check: { method: GET\|POST\|PUT\|PATCH\|DELETE, endpoint }` | container with **two** child lists: `children` (permitted) and `otherwise` (refused); both optional |

```php
['type' => 'accessGate',
    'id'    => 'may-write',
    // A concrete REQUEST, never a permission slug.
    'check' => ['method' => 'PATCH', 'endpoint' => '/api/acme/roles/{record}'],
    'children'  => [ /* the editor */ ],
    'otherwise' => [ /* a <dl>, and a notice saying which gate refused */ ],
]
```

**The plugin does not declare which permission gates the region, and there is no prop with
which to say.** The host looks the `check`'s method + path up in the live route table and
evaluates that route's own gate for the caller — the same `RoleChecker` calls
`RbacMiddleware` makes, through `POST /api/v1/me/permitted-actions`. Re-gate the route and
the page follows without an edit. A restated slug would be a second answer to a question the
route table already answers, and nothing would compare the two.

`endpoint` is an owned API path that may carry `{token}` segments in the ordinary
master-detail addressing. The gate is **not asked** until every token resolves: a
half-substituted path names a different route with a different gate.

**Two slots, not two negated conditions.** The pair could be written as siblings with
opposite `visibleWhen` polarity; declared as one node they cannot drift, and when such a pair
does drift it is the editable half that ends up showing.

**hidden / read-only / editable** is two nested gates — the outer on the READ request with no
`otherwise` (refused ⇒ the region is absent), the inner on the WRITE request with both. An
outer gate that refuses never renders the inner one, so exactly one refusal is ever on screen.

**A gate's answer is a control, never a fact.** It is published into a namespace of its own
that `textFrom`/`valueFrom`/`labelFrom`/`hintFrom` — and `defaultFrom`/`params.from` — do not
resolve against. `visibleWhen.access` is the only prop in the contract that names a gate, and
all it can do is decide whether a subtree renders. A page can act on what the caller may do
and still cannot state it as a property of the record (#895).

---

## Record pages — one record, with an address (#948)

A plugin feature is served at `/admin/x/{featureId}`. **One record of it is served at
`/admin/x/{featureId}/{recordId}`**, and the host seeds that second segment into the
master-detail context under the reserved name `record`. That is the whole mechanism: no new
block type, no extra descriptor key, and nothing for a plugin to import.

```php
// The list, and the link out of it.
['type' => 'dataTable',
    'source'  => '/api/acme/widgets',
    'columns' => [['key' => 'name', 'label' => 'Name']],
    // {field} placeholders are substituted from the row.
    'rowActions' => [['label' => 'Open', 'href' => '/admin/x/acme-widgets/{id}']],
]

// The record page's own tree reads the route's record the ordinary way.
['type' => 'dataRecord',
    'id'     => 'widget',
    'source' => '/api/acme/widgets/{record}',
    'fields' => [['field' => 'name', 'label' => 'Name']],
    'children' => [['type' => 'recordFields', 'from' => 'widget']],
]
```

**Unbound is a state, not an error.** On the feature page nothing has named a record, so
`{record}` does not resolve and the `dataRecord` renders its empty text instead of fetching
`/api/acme/widgets` — the collection — and presenting whatever came back as "the record this
page is about". The same tree therefore renders correctly at both addresses: a master-detail
pane where the selection comes from a click, a record page where it comes from the URL.

**A `screen:'crud'` feature gets a record page with nothing declared at all.** The host
derives it from the OpenAPI document the plugin already publishes: the row's Edit action
navigates to `/admin/x/{featureId}/{recordId}`, and the page renders the record's own fields
— as a form when the caller may `PATCH` it, and as a description list, with the reason, when
they may not.

**Two people can have the same record open.** Since SDK 1.285 the later save can be refused
instead of replacing the earlier one. The page then says who saved and when, shows what they
changed, keeps everything that was typed, and offers "Save mine" and "Use their version". A
field only the other person changed keeps their value, also with "Save mine". Your plugin takes
part in two places:

```php
use Whity\Sdk\Http\RecordVersion;

// Every record you hand out carries its version.
$public += [RecordVersion::KEY => RecordVersion::of($public)];

// Where you save: in one transaction, read the row with FOR UPDATE, then compare.
$current = $this->toPublic($row);
if (!RecordVersion::matches($request, $current[RecordVersion::KEY])) {
    return RecordVersion::conflict($current, $savedByName, $savedAt); // null when you don't know
}
```

The page sends the version in `If-Match`. A request without one is saved as before, so an app
that doesn't know about versions keeps working, and a plugin that hands out none sees no change.
A `form` block does the same when it saves to the address it loaded from. Tables on
`Sync\SyncController` and the records of workspace plugins need nothing: they have versions.

**An id the resource does not know keeps its URL and says so.** The host cannot answer
"does this record exist?" — only the plugin's own endpoint can — so a record page never
redirects and never 404s the address away. What renders is the page with a stated cause,
which is the difference between "you may not see this" and "this is broken".

## Issued documents — `documentViewer` (#947 item 4)

Core holds issued documents: a `documents` record with an identity, and one **immutable**
artifact per render appended to it. `documentViewer` shows one inside a plugin's screen.

```php
['type' => 'documentViewer',
 'documentIdFrom' => 'work-order.documentId',   // REQUIRED: a context reference
 'artifactIdFrom' => 'trail-event.artifactId',  // optional: PIN one version
 'emptyText'      => 'No work order issued yet.'],
```

**It declares no `source`, and that is the point.** Every `source`/`recordPath` in this
contract is ownership-checked against the routes the *declaring* plugin registered, so core's
`/api/v1/documents/{id}` cannot be named by a plugin — the same reason `ouScopePicker` has no
`source`. The host fetches core's own document routes under the caller's session and the
`documents:read` gate they already carry. There is no prop with which to point it elsewhere.

**No literal twin for `documentIdFrom`.** The four literal leaves (`heading`, `text`,
`badge`, `stat`) keep a required literal beside their `...From` twin because an unresolved
binding should still render *a* title. Here the fallback would be a *different document*, so
nothing renders until something names one and `emptyText` is what the reader sees meanwhile.

**Which artifact is on screen is always stated.** Without `artifactIdFrom` the viewer opens
on the **current** artifact and says so, with the count of the others and a picker for them;
an earlier artifact carries a warning naming the newer one. With `artifactIdFrom` it opens on
that artifact — the binding an append-only trail wants, so "what circulated on the 4th" shows
what circulated on the 4th — and a pin the record does not have is a **refusal**, never a
silent substitution of the current version.

**Renderer rules.** Fetch the record, then the chosen artifact's bytes, with the caller's
session; frame the bytes from a same-origin blob (an API response cannot be framed — core
sends `frame-ancestors 'none'` on every one). State the version on every render. Never draw
an empty frame: a browser that cannot display a PDF inline, an artifact whose media type no
frame can draw, a document that is missing or invisible, a record with no stored file, and a
failed storage read are five different sentences. There is no prop to hide the version history or the download, and none for height
or zoom.

**Preview is not view.** The designer previews an unsaved template. This views a persisted
artifact, and its only input is a document id — nothing accepts raw bytes or a template, so
the record chrome can never wrap something that was never issued.

## Print or save as PDF

Every blocks screen in the web app has **Print or save as PDF** in its header
(#2864, SDK 1.232). It makes a dated snapshot of what the person sees, the
"what the board looked like on 18 December" for minutes and audits, through
[Whity Render](Document-Render-Service.md#screen-snapshots), and opens it in a
new tab where the browser prints or saves it.

**What it contains.** A title (the screen's label), *Made by {name} on
{date} at {time} ({time zone})* and a line saying it is a snapshot, the values
the screen's `selector`s hold, then each block on screen in order:

| On screen | On paper |
|---|---|
| `section` / `card` title, `heading`, open `tab` label | a heading |
| `text`, `markdown`, `code`, `badge` | a paragraph (bound text as shown) |
| `alert` | an italic note |
| `stat`, `dataStat`, `keyValue`, `recordFields` | key facts |
| `table`, `dataTable` (every fetched row, not only the page shown), `timeline` | a table (up to 1,000 rows; a line says how many more) |
| `list`, `dataList`, `stages` | a list |
| `chart` | one grey bar chart per series, values on the bars, the largest bar (bar and pie) or the latest point (line and area) in ink; over 40 points, a table |
| a data block that failed or is empty | one plain line saying so |

Forms and inputs, buttons, modals and drawers, `inbox`, `flow` and
`documentViewer` do not print: a snapshot records what the screen showed, not
what it lets a person do. A hidden block (`visibleWhen`, an access gate's other
branch, a closed tab) prints nothing, because it is not on screen. While any
block is still loading the button asks the person to try again in a moment.

**Whose permissions.** The web app sends what it already shows; every value
came from the person's own session, through routes that check their own
permissions, so the PDF never shows more than they can see. The server checks
the screen is one `GET /api/frontend/features` serves this person (else 404),
that it is a blocks screen not opted out, and that the content is in the print
vocabulary within its limits (`ScreenSnapshotPrinter`, else 422 naming the
part). Who made it and when come from the session and the server clock, in the
workspace time zone, never from the request. Each print is one render against
the workspace's render limits; nothing is stored.

**Opting out and the paper.** Two optional descriptor keys:

```php
[
    'id' => 'orders-board', 'label' => 'Orders board', 'screen' => 'blocks',
    'requiredPermission' => 'orders:read', 'blocks' => [/* ... */],
    'printable' => false,              // no button, and the host refuses to print it
    'printOrientation' => 'landscape', // or 'portrait', the default
]
```

A mistyped value drops the descriptor like any other invalid field. The
features endpoint serves them to the app as `print: {printable, orientation}`.

**Not yet:** scheduled snapshots e-mailed to a list of people, and a print
view of the dashboard (its cards are core components, not blocks).

## Writing a new renderer (web / mobile / desktop)

A renderer is a recursive function `render(block)` that switches on `block.type`, maps each
type to a native widget, and recurses into `children` for containers. Checklist:

1. **Mirror the contract** from `BlockContract.php` (do not invent types client-side — request
   additions in the SDK so every platform stays in sync).
2. **Map semantics → native tokens/widgets** — `variant`/`tone`/`trend`/`level`/`align`/`columns`
   to your platform's design system. Never hard-code colors/pixels.
3. **Be defensive** — unknown type / bad props → a quiet placeholder; never crash; strings as text only.
4. **Data-bound blocks:** fetch `source` (already versioned) with the session; honor the
   loading/error/empty/ready states and the `{data}` envelope.
5. **Interactive blocks:** manage form state by input `name`; submit JSON to the (versioned)
   endpoint; render success / `422 {issues}` / error; gate triggers by `requiredPermission`
   via the capabilities endpoint.
6. **Endpoints are pre-versioned** — fetch/submit them verbatim (no client-side `/v1` rewriting).
7. **Child lists are declared, not assumed** — descend through `BlockContract::childSlots($type)`,
   not through a hard-coded `children`. `accessGate` carries a second list.
8. **Resolve `accessGate` through the host** — collect every gate's `check` from the tree, ask
   `POST /api/v1/me/permitted-actions` once for the page, and fail closed: while loading, on
   error, and for a gate whose endpoint still has an unresolved token, render neither branch
   (a pending gate is not a refused one). Never answer the question locally.

See `web/components/plugin/blocks/block-renderer.tsx` for the reference mapping of all 33
types and the data-bound/interactive state machines.

## Versioning

The contract is SDK-owned and SemVer-versioned (`Whity\Sdk\Sdk::VERSION`). New block types
are additive minor bumps. Renderers should treat unknown (newer) types as the defensive
placeholder, so an older renderer degrades gracefully against a newer contract.
