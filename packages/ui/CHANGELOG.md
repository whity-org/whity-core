# @whity/ui

## 1.2.0

### Minor Changes

- 59c0a4c: `OrderMenu` (`@whity/ui/order-menu`) is a small menu that says the order a list is in and changes it. The Forms screens' Responses tab has it: newest first or oldest first, remembered for the person.

### Patch Changes

- ec1ab52: A skin with numbers in circles centres their labels on a phone also when a note follows. A person’s avatar has a thin edge in the dark.
- 34e455d: A required name in two languages marks its title only: one language is enough, so the boxes themselves carry no star.
- 0bd6ca1: Stepper: a step passed without everything it needs keeps its number instead of a tick (`unfinished`).

## 1.1.0

### Minor Changes

- 8ca17ad: Display preferences carry `appMode`: easy mode, the full app, or null while the person has not chosen, and `appModeKnown`: false until that is known. `appModeStart` is what the workspace starts people with who have not chosen, `appModeAsked` whether they are asked after sign-in, and `askAppMode` the person's own choice to be asked.
- 8405ee9: Easy mode for plugins (SDK 1.252). `@whity/ui/easy` has the parts core's easy screens are made of, `defineWebExtension` takes `easyScreens`, and the host has `easy` and `theme`, which reads and sets light or dark without a reload. Display preferences carry `appModeOwn`: a plugin here brings an easy mode of its own.
- 8ec565e: `DataTable`'s phone `mainAction` is an outline button and takes `short`, one word to write on it. A list searched from the app's own field no longer says a second time that nothing matches. `useNothingFound` returns whether the line above the list says it.
- b579c28: One search field for a page: `usePageSearch`, `PageSearchNote`, `PageSearchActions` and `PageSearchProvider` hand a list's search to the app's own field; `SearchField` and `DataTable` do it by themselves inside the provider, and `SearchField` takes `inPlace` to stay where it is. `CommandPalette` takes `phone`, `closeLabel`, `scope`, `slashLabel` and `anchor`; `PhoneTabBar` takes `search`; `SearchScope` is new. A bar at the bottom of a page is marked `data-phone-dock`.
- 573ddb1: `@whity/ui/skin.css` draws a skin's icons, labels, marked titles, headline numbers, steps, tabs, badges and avatars. The kit names those parts with `data-slot`: `nav-icon`, `page-title`, `kpi`, `kpi-value`, `step`, `step-number`, `phone-tab`.
- c7a16d2: `Spinner` says its size as `data-size`, and `@whity/ui/skin.css` shows a skin's own loader in its place.
- a8a1640: `whity skin` makes, checks and previews a product's brand. `@whity/ui` has the component variants a skin chooses (`@whity/ui/skin.css`), and `LanguageProvider` takes the brand's own `words`.
- fbe7381: `SystemState` takes `brand` and `art`, so a product shows its own logo and drawing.
- b2aa657: `TabsList` never scrolls sideways: tabs that don't fit go into a "More" menu at its end, with their counts, and the open tab always stays in the strip. `TabsMoreLabelProvider` translates the word once for an app.

### Patch Changes

- d79872a: `AgentActivity` shows an item's `tool` only with Show technical details on.
- d24e20c: A width on a number `Input` sizes the whole field, buttons included, and a picked date, time or colour leaves room for its clear button.
- fbc0c13: The document editor and its theme picker say the product's own name.
- cd7b2cf: With a skin, the open tab and the text of a notice are always dark enough to read.

## 1.0.2

### Patch Changes

- 0152f59: Mark 21 entry points that no app imports as internal and deprecated for outside use: the `editor/*` building blocks of `editor/doc-editor`, and `agent-run-status`, `beta-warning`, `collapsible`, `color-card`, `menu-bar`, `switcher`, `time-picker` and `top-nav`. They stay exported and unchanged until the next major, which removes them. The README lists them.

## 1.0.1

### Patch Changes

- 5b8f7b6: The compact file field pads its chips by `p-inset-control`, the view toggle and
  the loading table clip their edge-to-edge children to their own rounded
  corner, so no shape preset cuts their content (WHIT-1225).
- 27b3e0d: The main button takes `rounded-control-pressed` while pressed at its standard
  size, and a selected toggle chip takes `rounded-control-selected`, so themes
  that morph (TH.18) change their corner; without such a theme nothing changes.
- Updated dependencies [75370b6]
- Updated dependencies [a6ffc53]
- Updated dependencies [5b8f7b6]
- Updated dependencies [27b3e0d]
- Updated dependencies [79f8370]
- Updated dependencies [64a09ca]
- Updated dependencies [83a5255]
  - @whity/tokens@1.2.0

## 1.0.0

### Major Changes

- f6841a5: Design system 2.2 foundation (document editor milestone M1).
  
  **Tokens v3** (`docs/design/tokens.json`): the 2.6 contrast fixes (`muted-foreground`
  oklch(0.52), `input` oklch(0.66) / dark oklch(0.52)), status text and tint colours,
  `primary-tint`, `divider`, `table-header`, `chart-6`, `plane-deep`, `mark-sheet` and the
  blueprint colours; literal radii (`rounded-control`, `-control-sm`, `-control-lg`, `-card`,
  `-dialog`; `rounded-md` is now 7px, `rounded-xl` 12px, and `rounded-3xl`/`-4xl` are gone);
  `shadow-plane*`, `shadow-float`, the `plane-lift` and `bg-blueprint-grid` utilities; sizes
  and motion variables with reduced motion; `--font-arabic` and `--font-display`; line heights
  of 1.5 for text and 1.25 for titles on every `text-*` size; a 14px body; and `text-2xs`
  (11px, the floor). `font-weight-bold` is removed: there is no 700. `fonts.css` declares only
  Noto Sans and Noto Sans Arabic 400/500/600, Geist Mono 400/500 and Readex Pro 600 (Latin and
  Arabic), and the 700 font files are gone.
  
  **Components:** `Button` is 36 / 28 / 40px with corners a quarter of the height, an outline
  `secondary`, a filled `destructive` and the plane under `default`; the `info`, `success`,
  `warning`, `purple` and `*-solid` variants are removed. `Badge` states are tinted pills; its
  `*-solid`, `purple`, `ghost` and `link` variants are removed. Menu, popover and dialog use
  `shadow-float`, 32px menu items with 8px corners and a 488px dialog; tooltips are ink, after
  500 ms. New: `Icon` (the 116 curated icons by name), `IconButton`, `ToggleGroup`, `Mark`,
  `Avatar`, `ActorChip` and `AgentRunStatus`, each also in the shadcn registry.

### Patch Changes

- Updated dependencies [f6841a5]
  - @whity/tokens@1.0.0

## 0.5.0

### Minor Changes

- 15716b3: Add `@whity-org/features/datetime`: `DateDisplayProvider` and
  `useDateDisplay()`, the one path a date takes to a screen. The hook carries both
  things a call site should never have to remember — the reader's resolved
  language, and whether this tenant has asked for dates to be off the screen
  entirely (`ui.hide_dates`, #1068). It exposes `date`, `dateTime`, `age`,
  `relative` and `dateColumns`, all of which return nothing when dates are hidden.
  
  **Breaking (`@whity-org/features`).** `formatRecordDate` and
  `formatRecordDateTime` are no longer exported from `@whity-org/features/record`,
  and the `./record/format` subpath is gone. They were one of six ways a date
  reached a screen, and a gated one of six is a setting that is 90% true. Use
  `useDateDisplay()` instead; it needs no locale argument, which is what eight of
  the twenty former call sites had forgotten to pass.
  
  Two behaviours changed in the consolidation. A wire timestamp is now read as the
  UTC instant the server meant — PostgreSQL returns `2026-08-25 14:02:11` with no
  offset, which `new Date()` reads in the *local* zone — and the formatters return
  `null` rather than the raw wire string for a value they cannot parse, because
  `formatter(x) ?? x` prints the timestamp the formatter has just declined to.
  
  **Breaking (`@whity-org/ui`).** `PluginVersion.releasedAt` becomes
  `releasedLabel`, and is optional. It was always display text in practice
  ("Current (Installed)", "2 weeks ago") printed verbatim, and a name that says
  "timestamp" over a field that is really a label is how an unformatted
  `2026-08-25 14:02:11` reaches a reader. This package cannot format a date — it
  has access to neither the reader's language nor the tenant preference — so the
  caller formats and omits.
  
  `RegistrySettingControl` now renders its inherited/overridden badge on `bool`
  controls too, when a caller passes `status`.
- 253d86e: A BLOCK SETTINGS view in document mode: the spacing around the selected block,
  how it behaves at a page boundary, and how wide it is.
  
  `@whity-org/ui` gains `FlowBlockLayout` (six optional keys on the four block
  types that have a box), `FlowBoxedBlock`, `blockAcceptsLayout` and the two
  bounds the renderer validates. `@whity-org/features` gains `FlowBlockSettings`,
  and `SideRail` gains an optional `blockSettings` slot.
  
  Document mode edits a block AS ITSELF — a heading is a line at heading size, a
  paragraph is a text area — which is most of why it reads like writing. That left
  nowhere for the things that are not the content. The panel goes in the rail's
  existing properties slot rather than a new tab, because "the properties of what
  I have selected" is the question that slot already answers on the canvas; a
  seventh tab would sit in the strip doing nothing whenever the canvas was open.
  
  `blockAcceptsLayout` is a TYPE PREDICATE, not a boolean. Written as a boolean it
  compiled at the call site and TypeScript then refused every property access
  after it — which was the check working: the renderer refuses layout keys on
  `pageBreak` and `spacer`, and a UI able to reach them would be offering settings
  the printer rejects.
  
  Every control is read by the renderer, and the bounds are the ones it validates,
  so an author cannot compose a document that is then refused. Defaults are stored
  as ABSENT rather than as a value meaning the same thing.
- 3a5e2d4: New `CopyBlock`: text the user is meant to copy somewhere else (a command, a
  config file, a token) with a copy button. It renders as left-to-right monospace
  code even in an RTL layout, can show a masked `display` while copying the real
  `value`, takes a `caption` (a file path, a field name) and translated
  `copyLabel` / `copiedLabel`, and reports each copy through `onCopy` so the
  consumer can toast a failure. Also in the shadcn registry as `copy-block`.
- 8d535d6: `DataTable` gains `sorting` and `search` props, the two halves of server-side
  list handling it was missing. Both are optional and nothing changes without
  them: sorting and global search stay client-side, which is what every existing
  caller is using.
  
  The table has supported server PAGINATION for a while but always sorted and
  filtered the rows itself, and those two facts do not compose. `getSortedRowModel`
  sorts the rows it was handed — the twenty five on screen — so clicking a header
  reorders one page and presents the result as a sorted list; page 2 then re-sorts
  a different twenty five. A global filter over the same table reports "no
  results" for a term whose match is sitting on page 4. Neither throws and neither
  looks wrong, so the only way to notice is to already know.
  
  Screens had started routing around it. The document library made its columns
  non-sortable on purpose and moved sort into its own toolbar, with a comment
  explaining that the alternative was shipping the untruth; that workaround is now
  a choice rather than the only option.
  
  `search` debounces before calling back — typing "engineering" is otherwise
  twelve requests — with the delay overridable per table via `debounceMs` and the
  default exported as `DATA_TABLE_SEARCH_DEBOUNCE_MS`. The input keeps its own
  draft so typing stays responsive while a request is in flight, and adopts an
  external change to `value` (a "clear search" control elsewhere on the page)
  without clobbering characters typed in the meantime.
  
  Per-column filters are unaffected in both modes. `manualFiltering` would have
  been the obvious way to stop the component filtering by the search term, but
  table-core has a single flag covering global AND column filtering, so setting it
  would have silently disabled the per-column inputs that around eighteen admin
  columns rely on. Keeping the term out of `state.globalFilter` does the same job
  with no collateral.
- b63f22a: Document mode's `figure` block can now be given an image.
  
  It could not before, and that made **Insert ▸ Image a dead command**.
  `newFlowBlock('figure')` starts as a 1×1 transparent PNG — the only honest
  empty state, since the flowing renderer refuses a remote source and an empty
  string would be a block that exists and cannot print — and nothing anywhere let
  the author replace it. The command appeared to work and put an invisible dot on
  the page.
  
  `@whity-org/ui` gains `judgeFigureFile`, `FIGURE_MIME_TYPES` and
  `DEFAULT_MAX_FIGURE_BYTES`; `FlowEditor` gains optional `maxFigureBytes` and
  `onError`. Both props are optional, so existing callers are unaffected — though
  a caller that omits `onError` gets a picker that refuses silently, which is why
  the designer wires it to a toast.
  
  **SVG is refused, and that is not an oversight about vectors.** An SVG can carry
  script, and this value becomes a `data:` URI rendered both in the browser and in
  headless Chromium; `element-content` already refuses script-carrying SVG data
  URIs on the canvas side. `accept` on the input is a convenience — the file
  dialog's "All files" option defeats it — so the JS check is the actual guard.
  
  The size cap is a client-side pre-flight, not the rule: the server caps a whole
  template at `documents.render_max_template_bytes` and the render service caps
  the payload again. It exists so somebody is told "that image is too big" while
  choosing it, rather than having a later save refused by a limit that names bytes
  instead of the picture they just picked. The default sits well under the server's
  because base64 inflates by about a third, and a client guard set equal to the
  server's would pass files the encoded template then fails on.
- 457921e: Blocks may contain blocks. `flattenBlock` expands a block to leaves, resolving
  nested `blockInstance` pointers; `wouldCycle` answers whether an insert would
  make a block contain itself; `blockChildIds` lists what a block points at
  directly. `BlockInstanceContent` gains an optional `blocks` prop.
  
  Everything is additive and nothing changes without it. `BlockInstanceContent`
  without `blocks` resolves a nested instance to nothing, which is exactly what it
  did before nesting existed — so an existing consumer is no worse off, and one
  that passes the library is strictly better.
  
  `makeBlockFromElements` no longer drops block instances from a selection. That
  is a behaviour change and it is the point: it used to filter them out and
  report success, so saving a letterhead together with its logo produced a block
  with the logo missing. A caller relying on the old filtering was relying on
  losing part of the selection.
  
  RESOLUTION RETURNS DIAGNOSTICS, NOT JUST ELEMENTS. Three things stop an
  expansion — the block is gone, it is an ancestor of itself, or nesting exceeds
  `MAX_BLOCK_DEPTH` — and all three look the same on the page: nothing is drawn.
  Elements alone cannot tell "this block is empty" from "this block is broken",
  which is how a hole reaches a printed document with nobody the wiser. So
  `flattenBlock` hands back what it could not draw, and the caller decides whether
  to say so: the designer shows a marker, print stays silent, matching the rule
  the unresolved-block marker already follows.
  
  A cycle is cut rather than refused. A block that contains itself is malformed in
  one branch of a tree whose other branches are fine — the parts that resolve
  still render, because turning one bad pointer into a blank page helps nobody.
- 0af5caf: Document mode's `table` block can be reshaped: `addTableRow`, `removeTableRow`,
  `addTableColumn`, `removeTableColumn` and `tableColumnCount`, with controls in
  `FlowEditor`.
  
  A table was frozen at the shape `newFlowBlock` created — two columns, one row,
  forever. Every cell was editable, which is what made the limit costly: the block
  looked like a working table and only revealed it could not grow when somebody
  had a third row to enter.
  
  THE INVARIANT THESE KEEP is that a table stays rectangular — every row holds
  exactly as many cells as there are columns. It is easy to add a column by
  pushing one heading and forgetting the body, and the result validates (the
  renderer only checks that rows are arrays), then prints with the last column
  missing from every row, which reads as a styling bug rather than as lost data.
  So they operate on the whole block rather than on one list, and the tests assert
  rectangularity after every operation and across a long mixed sequence.
  
  Removing the last row or column is refused. A table with no rows prints as a
  header with nothing under it, or with no header as nothing at all — an
  invisible entry in the document's reading order. The control is disabled rather
  than hidden, because a control that vanishes reads as a bug.

### Patch Changes

- 52997e6: `DataTable`'s sortable column headers are no longer mouse-only. The header cell
  renders a `<button>` inside the `th`, and the `th` carries
  `aria-sort="ascending" | "descending" | "none"`.
  
  Before this, a sortable header was a `<th onClick>`. A `th` takes no keyboard
  focus and has no activation behaviour, so **a keyboard user could not sort any
  table this component renders** — and with no `aria-sort`, a screen-reader user
  was never told which column the rows were ordered by, or in which direction.
  
  That was a known, deliberately deferred trade-off while sorting only reordered
  rows already in the browser. `DataTableServerSorting` changed the stakes: the
  header is now the only route to rows on OTHER pages, so on a 400-row table a
  keyboard user who cannot sort cannot reach row 300 by any means the UI offers.
  
  `aria-sort` is read off the resolved sorting state, so it is correct in both
  modes — the caller's sort in server mode, this component's in client mode.
  
  Nothing in the props contract changes and no caller needs edits. The whole cell
  stays the click target: the sort handler stays on the `th` and the button
  carries no handler of its own, so one activation — mouse, Enter or Space — is
  one toggle, and the third one still returns to unsorted. The button takes no
  `aria-label`, because a `columnheader`'s accessible name is computed from its
  contents and naming the button would rename the cell for every
  `getByRole('columnheader', { name })` selector aimed at it.

## 0.4.0

### Minor Changes

- b8ed390: Add two primitives for the offline-sync UI: `LockedScreen` (a full-page locked
  state, sibling of `AccessDenied`, for an offline-TTL-expired session) and
  `RadioGroup` / `RadioGroupItem` (accessible single-select on Radix, used by the
  field-level conflict resolver's per-field picker). Additive — new subpath exports
  (`@whity-org/ui/locked-screen`, `@whity-org/ui/radio-group`) + barrel re-exports.

## 0.3.1

### Patch Changes

- `globals.css` now sources its theme tokens from the new `@whity-org/tokens` package instead of a hand-maintained, manually-synced block — no visible behavior change, but removes a duplication risk between this package and `web/app/globals.css`. Also adds a CI guard that fails the build if a Next.js-only import ever appears in this package (it must stay usable from a plain Vite/Tauri SPA).

## 0.3.0

### Minor Changes

- Add a shared `AccessDenied` component (a full-page permission-denied card: icon, title, description, optional action) — unifies markup that was previously hand-copied across every admin page gating a whole route on a permission.

## 0.2.0

### Minor Changes

- Add a real, interactive `DataTable` (and its `Table` primitives), built on `@tanstack/react-table`: multi-column sort, per-column and global filtering, client- or server-driven pagination, column visibility toggling, column resizing, and custom cell renderers. Replaces the three previously divergent, hand-rolled table implementations across the app.
