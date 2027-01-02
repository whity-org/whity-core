# whity/plugin-sdk changelog

Every SDK minor, newest first: what it added for plugins and why it doesn't break them. This file replaces the ledger that was the docblock of `src/Sdk.php` (SDK 1.162, decision D7).

- **One entry per minor.** A pull request that changes the SDK adds its minor at the top, as `## 1.N`, and sets `Sdk::VERSION` and `composer.json` to `1.N.0`. The SDK lane hands out the number.
- **Additive.** Every 1.x minor only adds. An entry says so on its last line, and names what it deprecates and the replacement.
- **Read by CI.** `scripts/ci-sdk-version-collision.php` checks the top entry against `Sdk::VERSION` and the order of the entries; `scripts/sdk-coverage.php` checks that every minor here is named by a `since` in `docs/sdk-coverage/coverage.json`.

## 1.301

TELL AN AI APP HOW YOUR JOBS ARE DONE (WHIT-2353): an app connected to your product searched, read an operation in full, called it and searched again. `Contribute\PluginMcpGuidanceInterface` says it up front: `getMcpGuidance()` holds your texts in English and Arabic, for each toolset: `jobs` ("when the person wants X", the tools in order, and one line on how), `avoid`, and `next` (where the work stands). `chooseMcpGuidance()` is asked for each caller and answers with ids and whole numbers only, so nothing a person typed can become an instruction. `init_session` gives it, and your own address says the jobs on connecting. A line that names a tool the caller can't reach is left out. It gives no rights. The tools its jobs name come first in your own address's list.

`Mcp\ToolAnswer` lets a hand-written tool say what comes after it: `ToolAnswer::of($data)->next('bakery_plan_baking', ['order' => 7])`, and `ToolAnswer::refuse('why, and what to do instead')->next(…)`. The app reads `nextStep` with the tool and the ids already known, so it does not search again. Answers of hand-written tools are sent without indents.

Additive: one optional interface and one class. An older host doesn't have them, and a plugin that implements an interface its host doesn't know can't load, so require `^1.301`.

## 1.298

TWO COLUMNS, AND A CODE AT THE TOP OF THE SHEET (WHIT-2331): `FlowDocument::columns($first, $second)` prints two columns side by side, each filled with the same methods as the page, your own picture (`figure()`) included. `FlowDocument::letterhead()` prints a name, a title and, after them, a QR code with a few words under it. `FlowDocument::facts()` prints a row of key facts. A print service from before this prints the columns one under the other and the code under the letterhead.

Additive: three methods. An older host doesn't have them, so require `^1.298`.

## 1.297

STAGES IN A ROW, LARGE NUMBERS, OPEN GROUPS (WHIT-2330): the `stages` block reads one of the plugin's collections and shows each row as a stage, in order, with an arrow to the next: `labelField`, `valueField`, and optionally `hintField`, `statusField` and `toneField`. It stands in a row where there is room and one under the other where there isn't. A skin's `components.stat` also takes `figure`: a large number in the text's own colour, in its box. In a skin's `shell.menus`, an entry with `open: true` keeps its group open from the start.

Additive: one block, one more value of a skin choice and one optional key. An older host refuses a page with `stages` and a skin with either choice, so require `^1.297`.

## 1.296

WHAT IS WAITING, AND LISTS THAT SAY MORE (WHIT-2323): a frontend feature takes `count: ['apiPath' => '/api/…']`, as a customer screen already does: one of the plugin's own GET routes, under the screen's own permission, answering `{"data": {"count": 3, "urgent": true}}` for the person asking. The menus show the number beside the entry, red when `urgent`. `dataList` takes `codeField`, `statusField`, `toneField`, `detailFields` and `rowActions`: any of them turns each item into a row with a code, a name, a status, a line of detail and small buttons.

Additive: one optional key on a screen and five on a block. An older host leaves the count out and refuses a page with the new list keys, so require `^1.296` to use those.

## 1.295

THE CARD THAT MATTERS MOST, AND JOINED TABS (WHIT-2322): `card`, `stat` and `dataStat` take `featured: true` for the one card or number a person should see first. The page only says which; the brand says how it looks with `components.featured`: `brand` (on the main colour, Whity's own), `ink` (on the brand's dark) or `tint` (on the soft main colour). Everything inside it, buttons and links too, takes colours that read there. Mark one per page. A skin's `components.tab` also takes `segmented`: all tabs on one soft ground, the open one raised on it.

Additive: one optional key on three blocks, one skin choice and one more value of another. An older host refuses a page with `featured` and a skin with either choice, so require `^1.295`.

## 1.293

YOUR OWN ORDER REFERENCES (WHIT-2243): `$ctx->sales()` gives `Sales\SalesOrders` as your plugin. A web shop and a till that both take order `1001` with `create()` each get their own order, and `sourcePlugin` says which plugin took it. Through the container (`\Whity\app(SalesOrders::class)`) the host can't tell who asks, so there the second plugin still gets the first one's order: move to `$ctx->sales()`, or put your plugin's name in the reference. An order you took through the container isn't known to `$ctx->sales()`, because nobody noted whose it was; retry it the way you took it. If you declare your services, add `sales`.

ADD A CONTACT ONLY ONCE (#3426): `$ctx->contacts()->createUnlessExists($data, 'northwind.supplier_code', $profileId)` adds the contact, or answers the live one that already has that value in the field. Two requests at the same moment make one contact. It holds only among calls of this method: `create()`, `update()`, an import and a person can still give a second contact the same value. The person needs `contacts:write` also when the contact was there, and nothing on that contact changes.

Additive: one method on `Context\PluginScope` and one on `Contacts\WorkspaceContacts`, which only the host implements, and one name in `Context\Service`. `\Whity\app(SalesOrders::class)` works as before. A test double of your own that implements `WorkspaceContacts` needs the new method. Require `^1.293`.

## 1.292

A PRIVATE ANSWER IS REFUSED BEFORE IT RUNS (WHIT-1892): the host keeps no copy of a `PrivateAnswer`, so once a person approved an AI app's call there was nobody to give it to: the call ran and its answer was lost. Say `'answersPrivately' => true`, on a tool in `getMcpTools()` or under `mcp` in a route's schema, and a call that would have to be asked for first is refused before it runs, with the reason. An app that does not ask first is given the answer as before. For one that does, offer a read of its own that hands the answer over; reads are not asked about. It can't be used together with `resultAfterApproval`.

Additive: one optional key. Without it such a call still runs and its answer is lost; the host then writes a line naming the tool to the log, and the person reads in Approvals that the answer could not be passed on. An older host ignores the key.

## 1.291

RECEIPTS AND LABELS ON THE WORKSPACE'S OWN PRINTERS (WHIT-2155): `$ctx->printing()->receipt($request, $receipt, 'sale-1042')` prints on a printer in the shop, without the browser's print window. You say what it is for, a receipt or a label, and what is on it: `Printing\Receipt` is lines (a title, text, a name with its amount, a total, a rule, a QR code, a barcode), `Printing\Label` is parts with a place in millimetres. You never name a computer or an address, and a printer's own commands can't be sent. An admin chooses in Settings › Printers which printers your plugin may use; until then there is none.

It prints with the rights of the person whose request you pass: `printers:print` and a role the printer was given to, asked again when the computer takes the print. An AI app and an API key are refused. In a job pass null inside `PluginActor::act()`, and it is your plugin's own role that must hold them. The same key never prints twice in a workspace, whoever asks: you get the print it made, its state only when somebody else asked for it. A key is remembered until 30 days after its print ended, and always while it can still print; with anything else on it, it is refused. When more than one printer fits, `PrintRefused::CHOOSE` says so: show `printers()` and pass the id the person chose. `status($request, $key)` says how it went, never "printed": printers rarely say. Every refusal is a `Printing\PrintRefused` with a stable `reason`. Declare `printing` in `getServices()`: without it `$ctx->printing()` refuses, also for a plugin that declares nothing. Guide: "Print a receipt" in docs/wiki/Plugin-Development.md.

Additive: one method on `Context\PluginScope`, which only the host implements, and new classes. Require `^1.291`.

## 1.285

DATA THAT GOES FOR GOOD (WHIT-2087): a migration's `down()` runs when an operator goes back a version, and when an uninstalled plugin's 30 days are over. `$ctx->removingData()` tells them apart: true only during that clean-up. A `down()` that refuses to lose records asks it first, or it also stops the clean-up and the data stays. In a migration, name your plugin: `\Whity\app(PluginContext::class)->for(new AcmePlugin())->removingData()`. Example: "Step 5" of docs/wiki/Plugin-Development.md.

Additive: one method on `Context\PluginScope`, which only the host implements; `down()` keeps its signature. A plugin that doesn't ask works as before. To call it, require `^1.285`, or check `method_exists()` first and take an older host's silence for a rollback.

ASK BEFORE A SETTING CHANGES (WHIT-2114): implement `Contribute\PluginSettingsGuardInterface` and core asks you before one of your own settings changes, on the settings screen, its API or an AI app. `settingChanging(SettingChange $change)` gets the workspace (null for the deployment's own value), your bare key, the value now, the value asked for and who asked. Answer `SettingAnswer::fine()`, `SettingAnswer::warn($en, $ar)` (the person reads your words and must confirm before it is saved) or `SettingAnswer::refuse($en, $ar)` (nothing in the request is saved). Use it where a change would make stored data wrong, such as a currency setting while amounts exist that have no currency of their own. You are asked only about your own keys. You are asked only when the value in effect changes: `$change->afterInEffect` is what it will be once saved (a workspace that clears its value, `after` null, follows the deployment's value or the default), and a value that ends up the same as now is not asked. `$change->forEveryWorkspace()` is true when the deployment's own value changes: answer for every workspace without a value of its own; you may count across them with your own query, but never name one. The guard runs before anything is written, inside a read-only transaction rolled back after it, so a write fails; on PostgreSQL a query slower than 2 seconds is cut off. A throw counts as no answer and nothing is saved; its words are never logged. Core cannot stop PHP code that runs long without the database: it measures your time once you return, and an answer that took longer than 2 seconds also counts as no answer. The platform operator can still save a change with no answer. Only a person confirms: from an AI app (also when a person approved its request on the Approvals page, since the saved request runs as the AI app) or an API key, `confirm` and `override_unanswered` are ignored, and a warning or no answer stops its change with `409`, your words, and a sentence that a person must make it on the settings page. Don't start a transaction in your guard: it already runs in one, and another fails with "already active". A plugin switched off for the workspace is not asked, and its settings there can't be changed until it is switched on again (409), so its data still fits them. `actorProfileId` is the signed-in profile. Core never changes your stored data. Your own code saving through `PluginSettingsStore` is not asked; no other part of core writes your settings (the command line and workspace setup write core's own settings only; a workspace export only reads). `plugin.settings.changed` still follows every change.

On the API: a refusal is `409` with your words by key under `details`; a warning is `409` with `confirm_needed: [{key, message}]`, and the same request again with `confirm: [key, …]` saves it.

Additive: one new interface and two new classes in `Settings\`. A plugin that does not implement it is not asked, and an older host never asks. Require `^1.285` to implement it.

READ A PERSON'S DOCUMENTS (WHIT-2083): `$ctx->documentFiles()` gives a plugin that keeps copies somewhere else the issued documents one person may see, and their current PDF. Only that person can let your plugin: call `switchOn($request)` when they connect (a job, an AI app and an API key are refused with `Documents\DocumentsRefused`), `switchOff()` when they leave, and `has()` to ask. Until then every call is empty, whoever you name. `list()`, `find()` and `pdf()` name the person and follow the same permission and the same rules as the Documents page, asked again at every call; what they may not see is null, like what isn't there, and so is everything once they are suspended, removed or their account is switched off. `pdf()` gives nothing for a withdrawn document, throws `Documents\DocumentTooLarge` over 25 MB before reading the file, and puts every read in the activity log as your plugin's doing for that person, without the title. Read only. Declare `documentFiles` in `getServices()`: without it `$ctx->documentFiles()` refuses, also for a plugin that declares nothing, because the page that turns the plugin on names it.

Additive: one method on `Context\PluginScope`, which only the host implements, and new classes. Require `^1.285`.

ONE PERSON'S CALENDAR FOR A SYNC PLUGIN (WHIT-2075): `$ctx->calendar()` gives a plugin that keeps a person's calendar in step with an outside one what it was missing. The person switches it on themself with `switchOn($request)`; a job, an AI app or an API key can't, nor anybody for somebody else. From then on core asks at every call whether they still have, are active staff and may see calendars, and `has()` tells you. `between()` and `find()` read what is on it (events, meetings, time off, bookings) as `Calendar\CalendarItem`, with a `version` that changes only when the item does. A booking is its service and its time: nothing about the customer comes out. `keepOutside()` keeps an outside event with its whole-day flag, notes and place, and tells whether anything changed; the same reference from two runs at once makes one event. `removeOutside()` and `outsideRefs()` clean up, and `switchOff()` ends it and takes the rest away. `changeOwn()` and `cancelOwn()` change the person's own event after they changed it outside, by the rules of the web route and only if it is still as you read it, checked under the person's lock; otherwise they throw `Calendar\CalendarRefused` with a stable `reason`. Every write is in the activity log without what the event says. Declare `calendar` in `getServices()`: without it `$ctx->calendar()` refuses, also for a plugin that declares nothing. While the plugin is off in the workspace its outside events are hidden and take no time.

Additive: one method on `Context\PluginScope`, which only the host implements, and new classes. `Calendar\CalendarEvents` keeps working; prefer this one, which needs no workspace argument. Require `^1.285`.

AN EMAIL THAT CAME BACK (WHIT-2073): `\Whity\app(TrackedEmails::class)->send($this, $tenantId, $to, $subject, $email, 'invoice-42')` sends as `WorkspaceEmails::send()` does, and when the other mail server returns the email, the host calls `emailReturned(Mail\ReturnedEmail $email)` on your plugin and on no other. It says the workspace, your reference, a reason code (`no_address`, `mailbox_full`, `mailbox_closed`, `too_large`, `not_delivered`) and the time; never the address or the text. Implement `Contribute\PluginReturnedEmailsInterface` and require `^1.285`. The report has to reach the workspace's inbound email address, so silence is not proof that an email arrived; it can come twice, and whoever got the email can forge one, so never delete or close anything because of it.

Additive: one host service, one optional interface and one value object. `WorkspaceEmails` is unchanged; on an older host the new service is null, so send through that one.

TWO PEOPLE EDITING ONE RECORD (WHIT-1986): the later save replaced the earlier one without a word. `Http\RecordVersion` lets a plugin refuse it: put `RecordVersion::KEY => RecordVersion::of($record)` on each record you hand out, and where you save, answer `RecordVersion::conflict($current, $savedByName, $savedAt)` when `RecordVersion::matches($request, $version)` is false. Whity's record pages and edit forms send the version they opened in `If-Match`, show who saved, when and what, keep what was typed, and let the person choose. They send the version of `Sync\SyncController` too, and read its `409`.

Records of workspace plugins (`/api/x/...`) carry `_version` and check it on a change, a move and a deletion. An AI app's change that waited for a yes is refused when the record changed since it was asked for: on a record type (trash, restore, retire, delete, bulk), and on your own `PUT`, `PATCH` and `DELETE` addresses where a `GET` of the same address answers with a version. A tool you write by hand is compared only when it names its `version` (SDK 1.249).

Additive: a request without a version is saved as before, and a record without one is sent without. A plugin using the class requires `^1.285`.

## 1.284

IT'S ALREADY THERE (WHIT-2036): when a sync was cut off, a person can link the record that waits with one on the other side that looks the same, instead of sending it again. Core asks first whether that record still exists, so a connector offers this by implementing `Connectors\FindsRecord`: `find()` returns one record by its id, or null when it isn't there. To use it, require `^1.284`.

Additive: a connector without it works as before, and the person can send the record again or leave it.

## 1.282

A BATCH OF DOCUMENTS THAT GAVE UP (WHIT-2145): when the worker failed on every try, a batch from `Documents::issueMany()` stayed `running` for ever. Its status is now `Documents\BulkIssueStatus::FAILED`: nothing is running, and the items without a result wait. The operator can run it again; it is `running` then and goes on where it was, so a document is never issued twice. The person who sent it sees it in their Inbox. A plugin that waits for `isDone()` stops waiting, as for a cancelled batch: count `finished()` against `total` before saying that every document is made.

Additive: one more value of `status`. A plugin that doesn't know it reads a batch that isn't running.

## 1.281

FOUND BY WHAT PEOPLE SAY (WHIT-2034): someone who tells their AI app "I want more customers" uses none of your operations' words, so search found nothing. A toolset in `getMcpToolsets()` can now bring its own: `'everydayWords' => ['en' => ['more customers', 'nobody visits my shop'], 'ar' => ['زبائن أكثر']]`, at most 40 sayings of 60 characters in each language. When all the words of a saying are in the search, in any order, `search_operations` also answers `areas`, with your toolset's title and description, and lists your operations when none matched by itself. The toolset's titles count as sayings. Only people who can use the toolset are shown it. `init_session` and the list of areas now show a plugin's titles too, where they showed its id. An area stays with the plugin that has it: a second plugin whose namespace ends in the same name is refused.

Additive: one optional key. Without it nothing changes but the titles. An older host ignores the key.

## 1.280

NEVER THE SAME RECORD TWICE IN A CONNECTED PRODUCT (WHIT-2036): when a sync is cut off while it makes a record on the other side, nobody knows whether it arrived. `Connectors\OutboundRecord::$reference` is now a random text for each new record, the same on every try, and empty for one that is linked. It says nothing about the workspace, a person or the record. If the other product takes a key against repeats, send it as that key (`Idempotency-Key: <reference>`). If it has only a free field, write it there, look for it before making a new one, and give it back as `Connectors\OutsideRecord::$reference`: then Whity links the record by itself, within the same connection and kind of record. Without it, a person is asked on the connection's page before the record is sent again. A try that gets no answer is repeated at most three times. To use them, require `^1.280`.

Additive: both have a default, and a connector that ignores them works as before.

## 1.279

A LINE OF HELP UNDER A FORM FIELD (WHIT-1995): a form had no place to explain a field, so a plugin put a paragraph above the form. On a block screen every input now takes `help`, plain text or `{en, ar}` like its `label`. On a `screen: 'crud'` form add `I18n\FieldLabel::help('Printed on the label.', 'يُطبع على الملصق.')` to the property in the request body; it is the OpenAPI marker `x-whity-help`. The line stands under the field and is linked to it, together with the field's error, so a screen reader reads both. It is shown as written, never as HTML or Markdown, with at most 200 characters in each language (`FieldLabel::HELP_MAX_LENGTH`): a longer one is refused.

Additive: a field without help is drawn exactly as before, and an older host shows the form without the line.

## 1.278

WHOSE CARD IS IT (WHIT-1988): a customer's code shows whose card it is, not who holds it. Before a reward, someone now asks the customer their name. In code that hands rewards over, show the person at the counter "Ask for their name", then `$account->contactName` and `$account->mobileEnd` (the last 3 digits of the mobile), and after they say it matches call `redeem($account->id, $rewardId, $ref, $profileId, checked: Accounts::CHECKED_NAME)`. Without `checked` it is refused with `LoyaltyRefused::NEEDS_CHECK` and nothing is handed over. `$account->needsCheck` is false where the workspace turned the check off. Ask an open question, and never pass `checked` when nobody asked. **Only a person can check a name:** `$profileId` must be the person signed in to Whity whose request it is, and core keeps who it was. A job, a schedule, an event listener told later, a public address, an API key and an AI app get `LoyaltyRefused::PERSON_ONLY`. Earning never needs it. `FakeLoyaltyAccounts` does the same; `needsCheck: false` turns it off `names:` and `mobileEnds:` say whose cards they are, and `personIsHere: false` acts as a job or an app.

**Change your plugin if it calls `redeem()`:** the check is on by default, so a reward handed over without `checked` is refused on a host with 1.278. Require `^1.278`: an older host doesn't know the argument.

Additive in the types: one optional last argument on `Loyalty\Accounts::redeem()`, three optional ones on `Account`, three constants. Only the host implements `Accounts`; a test double of your own that implements it needs the new argument too, or use `FakeLoyaltyAccounts`.

## 1.276

NAMES FOR COLUMNS AND FIELDS (WHIT-1985): a `screen: 'crud'` feature named each column and field from its key, so `is_published` read "Is Published" in Arabic too. Add `I18n\FieldLabel::of('Published', 'منشور')` to the property in the route's `schema` and the list, its sorting and filters, a print or an export of it, the forms and the record page all use that name, in the reader's language. It is the OpenAPI marker `x-whity-label`. Declare it on the row the list returns and on the body a create or update takes.

Additive: a property without a label keeps the name made from its key, with one name everybody reads that one, and an older host ignores the marker. To use the class, require `^1.276`.

## 1.273

THE WORKSPACE'S TIME ZONE AND TODAY (WHIT-1951): `$ctx->dates()->timeZone()` answers the workspace's IANA zone name, such as `Asia/Amman`, and `$ctx->dates()->today()` its current date, as a `DateTimeImmutable` at the start of the day in that zone (00:00, or 01:00 where the clocks jump forward at midnight). A plugin no longer works out the day itself, and so no longer gets it wrong in UTC after midnight. There is no new setting: it is the workspace's Time zone setting, else the installation's, else `UTC`, the same one the template engine reads. Like `country()`, both read the workspace at each call and need no declaration; call them once per request or job, not per row. Require `^1.273`: on an older host the methods don't exist.

Additive: two methods on `I18n\WorkspaceDates`, which only the host implements. A plugin that reads the `timezone` setting itself keeps working; replace it with these.

## 1.263

WHAT YOUR CODE READS FOR AN AI APP (WHIT-1849): when an AI app calls a tool, a resource or a preview you wrote, core's services now answer as they already did for a route the app calls. Lists of people leave out the ones the workspace keeps private, and a call through `WorkspaceSetup` needs a permission the app was given too. In all of these, routes included, `AuditTrail::entries()` says what was done, when and by whom, and `metadata` is empty. A preview follows the same rule because the app reads its rows through `get_proposal`; `peopleOnly` rows follow it too.

Additive: no signature changes, and your code reads the same as before for a person on the web, an API key and a job. If a tool answered from `metadata`, read it from your own tables instead, and decide there what an app may know.

## 1.262

ARABIC MONTHS BY COUNTRY (WHIT-1837): in Iraq, Jordan, Lebanon, Palestine and Syria December is كانون الأول; elsewhere, and where the country isn't known, it is ديسمبر. Core now follows the workspace's country, and a plugin can print the same names. In PHP, `$ctx->dates()->arabicMonths()->date($day)` writes a day, `name(12)` one month, and `$ctx->dates()->country()` answers the country or null. It needs no declaration. `Whity\Sdk\I18n\ArabicMonths` holds the names and the rule. In a screen, `new Intl.DateTimeFormat(host.dateLocale, …)` with `useWhityHost()`, or `ctx.dateLocale` from `whity.ready()` in an embedded page. There is no new setting: the country is the one in the main language when that is Arabic with a country (`ar-JO`), else the time zone's.

Additive: one class, one interface, one method on the scope, one key for screens. A plugin that prints its own month names keeps them; replace them with these so a reader sees one set. On an older host `dateLocale` is absent: fall back to `language`.

## 1.261

WHAT AN APPROVED CALL ANSWERS THE APP (WHIT-1844): once a person approves what an AI app asked for, `get_proposal` tells the app that it is done, which operation it was, and a reference: the proposal's number, and the record's when the answer has a whole number under `id`, at the top or in `data`. The answer itself stays with the person. An operation whose answer holds nothing about people can say so with `'resultAfterApproval' => 'full'`, on a tool in `getMcpTools()` or under `mcp` in a route's schema, and the app then reads all of it. `full` is the only value: a tool with another one is refused, and a route's is ignored.

Additive: one optional key. A tool or route without it now answers "done" where the app used to read the whole answer, so add the key where the app needs more than a reference to go on. An older host ignores the key.

## 1.259

JOBS WORTH TIMING (WHIT-1819): while an operator compares two looks, a plugin can say how long its own jobs take with each. A web extension names them, `jobs: [{ id: 'write-question', label: { en: 'Writing a question', ar: 'كتابة سؤال' } }]`, and a screen calls `useWhityJob('write-question', started)` and the function it answers once the work is saved. The host counts totals for each look, never who or what, and sends nothing outside a comparison. `useWhityHost().skin.compared` says whether this person takes part, for a "tell us what went wrong" that should stay open that long.

Additive: one optional key, one hook, `job` on the host and `compared` on its skin. PHP is unchanged.

## 1.258

A ROLE'S NAME PER LANGUAGE (WHIT-1758): `PluginRolesInterface::getRoles()` takes `'label' => ['en' => 'Lab manager', 'ar' => 'مدير المختبر']` beside `description`. People read it wherever Whity names the role, in their own language: the People and Roles pages, the workspace switcher, invitations and approval routes. English is required, and stands in for a language without a name. A workspace can write its own in Translations (domain `roles`), and that one wins. A manifest's role labels are used the same way. The key stays what the host stores and what permissions refer to.

Additive: a role without a label reads as before, and an older host ignores the label.

## 1.257

A SKIN'S CHARACTER (WHIT-1814): what still made two products look alike. `icons` says how every icon is drawn (weight, ends, two-tone), what stands behind the menu's (a tile or a circle, filled for the open page), and takes a skin's own SVG for an icon by its name. `typography` gains `labels`, a face for buttons, the menu, tabs and badges; `headingWeight` and `labelWeight`, up to 900 from the skin's own files; `headingMark`, a highlighter behind a page's title, line by line; `textLine`; `headingScale: "poster"`; and `numbers: "heading"`. `components` gains `stat`, `step`, `tab`, `badge`, `avatar` and `header`, and new variants: `button: "bold"`, `card: "outlined"`, `field: "soft"` and `navigation: "icon"`. Tables, forms and long text stay quiet in every skin; put `data-skin-calm` on a region of your own that must, such as a marking screen. A plugin's own list of steps follows `step` with `data-slot="step"`, `data-state` (`done`, `current`, `next`) and `data-slot="step-number"`. In PHP: `Skin::icons()`, `iconFile()`, and new arguments of `typography()` and `components()`.

Additive: a skin that sets none of these looks as before. An older host refuses a skin that uses them, so a plugin that ships one must require `^1.257`.

## 1.256

THE REST OF A BRAND'S PICTURES (WHIT-1772, WHIT-1773): `brand.icon` is the app's icon with its own background, for an installed app and the browser tab, with a file for phones that cut icons to a shape and one for 16 pixels; before, the mark was always put on white. `brand.standalone` is the logo where the product stands alone: signing in, an error, a public page, offline. `brand.loader` takes the place of the spinner while a page or a panel loads. `art.error` and `art.home` are drawings for error pages and for Home. An icon or logo a workspace sets by hand still wins over the skin's. In PHP: `Skin::icon()`, `standaloneLogo()`, `loader()`, `errorArt()` and `homeArt()`.

Additive: a skin that sets none of these looks as before. An older host refuses a skin that uses them, so a plugin that ships one must require `^1.256`.

## 1.255

SIGNING IN FROM A PLUGIN'S OWN APP (WHIT-1810): `'public' => 'token'` on POST `/api/<slug>/auth/<name>` opens one route to an app that has no session yet, so it can swap a one-time code for a token. A `rateLimit` from 1 to 60 calls a minute per address is required, and the route isn't registered without it. The host removes cookies and credentials, takes small JSON bodies only, refuses other sites' pages, sends the answer as `no-store` and keeps codes and tokens out of its logs. The handler decides everything from the code, which must be random, used once, short-lived and bound to the app with PKCE. A plugin installed from a store needs a live Verified mark. The rules and a checklist are in `docs/wiki/Plugin-Sign-In-Exchange.md`.

Additive: one new value for `'public'`. An older host refuses a route that has it, so add the key only when `Sdk::VERSION` is 1.255.0 or higher.

## 1.254

THE MOMENT AFTER SIGN-IN (WHIT-1805): two ways in for a plugin. `useAfterSignIn({ id, kind, wants })` from `@whity/plugin-sdk/web`, in an overlay, takes a place in core's queue, so a plugin's own question (`setup`) or tour (`tour`) never opens on top of a splash screen or another plugin's. And `Contribute\PluginSplashesInterface` brings ready-made splash screens, each a `Splash\Splash` with words in English and Arabic, a picture and one link. They are offered in Settings where the plugin is on, start a draft that belongs to the workspace, and are seen by nobody until a person publishes them. One with problems is dropped with the reasons in the log; the plugin keeps loading.

Additive: nothing changes for a plugin that uses neither. An older host never calls `getSplashes()`, and its web build has no `useAfterSignIn`, so a plugin that uses the hook must require `^1.254`.

## 1.253

MORE OF A BRAND IN A SKIN (WHIT-1774): five things a skin couldn't say. `brand.ink` is the brand's own near-black: text on the brand colour where it reads at least as well as white, and the ground of an ink-toned menu. `theme.colour.overrides.<mode>.brand-foreground` now counts when it reads (4.5:1); before, it was replaced without a word. A heading font may have a 700 file, and headings, and only headings, are then drawn with it. `typography.numbers: "text"` draws figures in tables and totals in the text face, still in columns. Two new variants: `button: "flat"`, a plain fill and a bold label, and `navigation: "raised"`, the open page on the card colour with the highlight at its start. In PHP: `Skin::ink()` and `typography(numbers: 'text')`.

Additive: a skin that sets none of these looks as before, unless it set a readable `brand-foreground`, which now shows. An older host refuses a skin that uses them, so a plugin that ships one must require `^1.253`.

## 1.252

EASY MODE (WHIT-1820): a plugin can be part of the mode with large text and a few big buttons. `Contribute\PluginEasyModeInterface` adds up to four big actions to its Home, one GET route that says what is next for the person, names the plugin's roles that start in it, or says the plugin brings an easy mode of its own (`own`), and core's then stays out of the way in that workspace. In a web extension, `easyScreens` are easy versions of its screens at the same address, built from `@whity/ui/easy`, and the host has `easy` and `theme`, which reads and changes light and dark without a reload. `Easy\EasyMode` reads a person's mode on the server, and `adopt()` hands over an answer they already gave the plugin, with "don't ask me again". `Testing\FakeEasyMode` stands in for it. See docs/wiki/Plugin-Easy-Mode.md.

Additive: a plugin without it works in easy mode as before, except that a screen with `<ScreenLayout focus />` now keeps core's bar there, with Home and Leave easy mode. An older host ignores the interface and `easyScreens`, and has neither `host.easy` nor `host.theme`, so a plugin that reads those must require `^1.252`.

## 1.250

ASKING FIRST ABOUT A FILE (WHIT-1794): a list for private chats can have a question about a file its staff attach, such as one the plugin made that isn't meant for the people on the list yet. The source implements `Chat\ChatListFileQuestion`, whose `askBeforeAttaching()` gets the list and the file's SHA-256 and answers a sentence in English and Arabic, or null. The message box shows it with "Remove" and "Attach anyway". It asks and never refuses: a plugin that throws or answers something else is logged, and the file is attached as before. Private people are not asked.

Additive: a source without it works as before. An older host never calls it.

## 1.249

APPROVALS THE PERSON CAN TRUST (WHIT-1766): three optional keys on a tool in `getMcpTools()`. A row of its `preview` with `'peopleOnly' => true` is shown to the person and never given back to the agent, which only learns that something was shown; any value but `false` counts. `version` names the version of the record a call acts on, and an approved call is refused when the record changed after the card was made. `title` and `titleAr` are what the card calls the tool, in the person's language. The same rules hold for one call and for a list of up to 50 (`call_operation_for_list`), where the first row of the preview without a `before` names the item.

Additive: optional keys only. An older host ignores them, and would hand a `peopleOnly` row to the agent, so a plugin that marks one must require `^1.249`.

## 1.248

A SKIN'S PICTURES PER LANGUAGE (WHIT-1767): a wordmark in Arabic letters can now show to Arabic readers and the Latin one to everybody else. `brand.logo`, `brand.mark`, `signIn.artwork` and `art.empty` may have an `en` and an `ar`, each with a `light` and a `dark` file. A language without its own shows the default, and one without a dark file shows its light one. `art.empty` may also be a picture with a dark file, not only one file. In PHP, `Skin::logo()`, `signIn()` and `emptyArt()` take a language. `artIn(picture, language)` chooses in TypeScript, and `WorkspaceSkin::current()['brand']` has `names`, `logo` and `mark` for server code. `validateSkin` and `whity skin check` point out a logo that is one file for both alphabets, until the skin names a file for one of them. A child skin's picture now replaces its base's whole, so its own logo never shows its base's dark one.

Additive in the file: a skin with one file works as before. In a compiled skin, `payload.art.empty` is a picture instead of an address; no release had it.

## 1.247

WORDS FOR PRIVATE CHATS (WHIT-1745): a plugin with lists for private chats can name them in its own words. `Contribute\PluginChatListLabelsInterface` returns `section`, the heading over the chats in the staff's Chat, and `people`, the heading over the staff a private person can write to, each in English and Arabic. Without them Whity says "Private chats" and "People you can write to", and it does so too where two plugins with lists don't say the same. Settings, roles and reports keep Whity's words.

Additive: one new interface. A plugin without it sees no change, and an older host ignores it.

## 1.246

INVITING THE PEOPLE ON A LIST (WHIT-1749): a plugin with lists for private chats can let the list's managers invite its people who have no account yet. The source implements `Chat\ChatListInviteSource`, whose `invitees()` names each person as a `Chat\ChatListInvitee`: your own key, a name, an email address, and their profile once you know it. Core decides who may invite and how many emails go out in a day, and asks the source again just before each one, so whoever left the list gets none. An invitation makes a customer of the workspace, never a member of staff. When one is accepted, `membership.customer_joined` carries `annotations.chat_list` with the list's `type` and `id`, your key as `person`, and the `name` you gave: store the profile and call `Chat\ChatLists::changed()`.

Additive: one interface that extends `ChatListSource`, and one class. A source without it sees no change.

## 1.245

A WORKSPACE CAN BE DELETED (WHIT-1368): an owner can delete a workspace, which first closes for 14 days. `workspace.deletion_scheduled` and `workspace.deletion_cancelled` say when that starts and when an owner keeps it; delete nothing on either. `tenant.deleting`, `tenant.deleted` and `tenant.deleted.async` still fire when the data goes, with the same payload. A payment plugin can implement `Billing\RenewalControl`, so that renewal stops when the workspace closes and starts again if it is kept.

Purely additive: two events and one optional interface. A payment plugin without it keeps working; its customers cancel their subscription before they can delete a workspace.

## 1.244

A WORKSPACE'S EXPORT (WHIT-1367): a plugin adds its data to "Download everything", the copy an owner can take of a whole workspace. The plugin class implements `Contribute\WorkspaceExportPart`, and core calls it in the background with the workspace in scope and a `Workspace\ExportWriter`: `records()` writes a file with a record per line, from a generator for a large table, `file()` writes one file, and `leftOut()` says in the README what is not there. Write only this workspace's rows, no secrets, and nothing an owner can't read in Whity.

Purely additive: two new interfaces. A plugin without one keeps working; the README names it as a plugin whose data is not included.

## 1.243

LISTS FOR PRIVATE CHATS (WHIT-1741): a plugin says who is on its lists, such as a class with its coaches and its learners, so that private people can write to the staff who look after them without seeing team chat. `Contribute\PluginChatListsInterface` returns one `Chat\ChatListSource` for each kind of list, and a source answers a `Chat\ChatList`: the staff (`Chat\ChatListStaff`), the private people, how many have no account yet, the last day and the starting settings of a new group. Core keeps its own copy, asks again within a minute of `Chat\ChatLists::changed($type, $id)`, and checks every list once a night. `ChatLists::group($type, $id)` answers the list's group. In tests, `Testing\FakeChatLists`. Core owns the chats and the rule for who may write to whom.

Additive: new classes only. A plugin that supplies no list sees no change.

## 1.242

SKIN NAMES (WHIT-1738): a skin's check now knows what it names in Whity. `MENU_IDS` and the type `MenuId` list Whity's own menu entries, the skin schema offers them while you type, and `validateSkin` warns about an entry that doesn't exist and suggests the nearest one. A plugin's screen is `plugin-<feature id>`. With the new option `texts` (key to words) it also warns about a key in `words` that no text has. The `whity` command does all of this without installing anything: `whity skin make`, `check`, `preview`, `build` and `words`.

Purely additive: one list, one type and one option. An unknown id or key stays a warning, so every skin that was accepted still is.

## 1.241

PRIVATE ROLES (WHIT-1735): a plugin can say that the people who hold one of its roles are private, such as the learners of a school. `'private' => true` in `getRoles()`, or `"private": true` on a role in `plugin.json`. Core's lists of people, searches and pickers leave somebody out for a connected AI app when all their active roles in the workspace are private. People in Whity and API keys see the lists as before, and headcounts still count everybody. The mark is stored with the role, so it stays when the plugin is disabled, and an administrator can't remove it. The plugin still decides what its own routes and tools answer (`Mcp\CallingApp`).

Additive: a role without the key is ordinary, and an older host ignores it. A `plugin.json` with it needs `"sdk": "^1.241"`, because an older host refuses a key it doesn't know.

## 1.240

PRIVATE ANSWERS (WHIT-1734): an answer sent with `Cache-Control: no-store` is handed over once and the host keeps no copy of it. `Http\PrivateAnswer::mark($response)` sets that header on a route's answer; a hand-written MCP tool returns `new PrivateAnswer($data)`. Before, a call with an idempotency key had its answer kept for 24 hours, and an approved proposal and an undo record could hold it for longer. Now a retry with the same key does not run again and is told that the answer was already handed over (a `GET` runs again instead), an approved run keeps only that it ran, and no undo is recorded. `class_exists(PrivateAnswer::class)` tells a plugin that the host does this.

Additive: one new class. A route that already sent `no-store` changes: its answer is no longer replayed to a retry.

## 1.239

WHICH APP IS CALLING (WHIT-1729): `Mcp\CallingApp` tells a plugin which connected AI app made the current MCP call, so a screen that asks a person to confirm something can name the app that asked. A route handler reads it with `CallingApp::of($request)`; an authored tool or a resource reads `McpToolContext::$app`. It has the app's `id`, the same as in `McpConnections::apps()`, its `name` and its `kind`. It is null when no app made the call or the host can't tell which. The name is what the app calls itself, so it is not proof of who the app is. No token, token id or client id is in it.

Purely additive: a new class and one new optional constructor argument, last; nothing is deprecated.

## 1.238

SKINS (WHIT-1722): one folder, `skin.json` and its files, that brands the web app. `Skin\Skin` builds it in PHP and `defineSkin` (`@whity/plugin-sdk/skin`) in TypeScript, and both write the same file; `resources/skin.schema.json` is its schema. `Skin\SkinValidator::folder($dir)` lists what is wrong, where, and how to fix it. A plugin ships skins with `Contribute\PluginSkinsInterface::getSkins()`, or lists the folder under `skins` in `plugin.json`. `product.json` or an administrator chooses one for the installation, and a workspace may choose another for its own look. `PluginScope::skin()` (`Skin\WorkspaceSkin`; `Context\Service::SKIN`) gives server code the live colours, a readable label for any colour, and the skin's words. In the browser, `useWhityHost().skin` (or `useWhitySkin()`) gives screens the same, with the chart colours, real font families and the brand's name, and a web extension may fill two named places, `sign-in.aside` and `home.hero`, while its own skin is in use. A skin's `theme` is a theme v1 body, unchanged.

Purely additive: new classes, one optional contribution interface, one new host service, one new key on the host object and one new optional key on a web extension. Themes and `getThemes()` work as before.

## 1.233

WHITY ID ACCOUNTS (WHIT-1635): two hook events, `Events::IDENTITY_ACCOUNT_CLOSED` (`identity.account_closed`) when a person closes their Whity ID and `Events::IDENTITY_ACCOUNT_DELETED` (`identity.account_deleted`) when it is deleted 30 days later, both with `profile_id` and `tenant_ids` (the workspaces they are a member of) and fired with no workspace. On deletion the profile is already "Deleted person" with no email or phone and its memberships stay; a plugin stops what would still reach or charge that person, such as their own subscriptions renewing. `workspace.owner_added` now also fires when the only owner's Whity ID is deleted and the longest-serving admin becomes the owner (`added_by` and `offer_id` null), and `workspace.owner_removed` has a fourth `via`, `account_deleted` (`removed_by` null).

Purely additive: two new event constants and a new value for an existing payload key; nothing is deprecated.

## 1.232

PRINT A BLOCKS SCREEN (#2864): every `screen: 'blocks'` screen gets "Print or save as PDF", a dated snapshot of what the person has on screen with the values its selectors hold, made through Whity Render with the person's own session, so it never shows more than they can see. The header says who made it and when. Two optional descriptor keys: `printable` (`false` takes the button off and the host refuses to print the screen) and `printOrientation` (`'portrait'`, the default, or `'landscape'`). Charts print as the register says a chart prints on paper: grey, the one bar that matters in ink, values on the bars, no legend.

Purely additive: two new optional descriptor keys; a screen that declares neither prints, portrait.

## 1.231

CASCADING SELECTORS, A DEFAULT AND THE URL (#2861): a `selector` now takes the same optional `params` as the data-bound blocks, so one selector can narrow its own owned `source` from another's value (term, then faculty, then programme). Picking a different parent clears every selection that depends on it. `defaultField` names a row field whose truthy value marks the option chosen before any click (the current term), and `default` is a fixed value instead; a selector takes one or the other. `syncToUrl` (on by default on feature screens) keeps the selection in a query param named after the selector and reads it on load, so `/admin/x/{screen}?term=2026-1&faculty=12` opens the screen already filtered and a row action's `href` can link to it. `allowAll` adds an "All" option, in the reader's language, that clears the filter. The validator refuses `default` with `defaultField`, an empty one of either, and a selector whose `params` read its own selection. `source` is ownership-checked exactly as before; only the whitelisted query params interpolate.

Purely additive: five new optional props on `selector`; a selector without them behaves as before.

## 1.228

CONNECTED AI APPS (WHIT-1670): `Mcp\McpConnections::apps()` lists the AI apps people connected to the workspace over MCP, one row per person and app, recorded the first time the app used a token: what it calls itself ("Claude"), how it signs in, the MCP address it last used, when it was first and last seen, and whether a person removed its access. A plugin can show "Claude connected" on its own pages. New events `mcp.app.connected` and `mcp.app.revoked`. People see and remove apps through core's `/api/mcp/apps` routes; a removed app is refused until it signs in again (migration 460). Also documented, with no new types: the toolset declaration keys `guided`, `writesNeedApproval` and `toolListLimit` on `PluginMcpToolsetsInterface`.

Purely additive: one new method on a host service plugins never implement, and two new event names.

## 1.224

KPIS BY THE WORKSPACE'S OWN PERIODS AND FOR A UNIT'S TREE (#2863): `Metrics\Metric::PERIOD` is a new cadence, the periods of one of the workspace's own calendars (terms, semesters, fiscal years), each with its own first and last day. A metric that counts by its dates alone offers it by adding `PERIOD` to `cadences()`; `Metrics\MetricRequest` then carries `periodId` and `periodKey` with the same `from`, `to`, `fromAt`, `untilAt` and `asOf`. `Metrics\PeriodCalendars`, a host service, lets a plugin keep its own calendar in step with its own table of terms: `for($this)->sync($key, $name, $periods)` with `Metrics\CalendarPeriod`s (a stable key, a name in English or Arabic, two days), `periods($key)` and `remove($key)`; its keys go under the plugin's namespace, people can't change it in the settings, and refusals throw `Metrics\PeriodCalendarRejected`. `Metrics\CountsByOu`, an optional interface beside `Metric`, says with `byOu()` that a metric can be counted for an organisational unit and every unit beneath it; `MetricRequest::$ouId` names the unit and `$ouIds` lists it with its descendants, walked by core inside the workspace.

Purely additive: a new constant on `Metric`, an optional interface instead of a new method on `Metric` (so 1.221 metrics keep compiling), new trailing constructor arguments with defaults on `MetricRequest`, and a new host service. Week, month, quarter and branch KPIs are asked exactly as before.

## 1.223

LIVE UPDATES FOR PLUGIN DATA (#2862): a plugin declares the topics it says changed with `Contribute\PluginLiveTopicsInterface` (`getLiveTopics()`: topic => the permission needed to hear it, the plugin's own or a core one), and says one changed with `PluginScope::liveUpdates()->changed('results', $examId)` (`Live\LiveUpdates`; `Context\Service::LIVE_UPDATES` for plugins that declare their services). The browsers of people in the same workspace who hold the topic's permission, where the plugin is on, hear `{plugin, topic, scope}` on the live-updates line and nothing more. Every data-bound display block (`dataTable`, `dataStat`, `dataList`, `chart`, `timeline`, `inbox`, `flow`; not `dataRecord`, whose children may be a form) accepts `liveTopic` (one of the plugin's own topics, written bare; the host qualifies it with the plugin's namespace) and `refreshSeconds` (60 to 86400, how often it fetches again while the line is not open); the block fetches its own `source` again with the person's session, a moment after the nudge. `Live\LiveTopic` holds the shapes. Where there is no hub (the queue worker, the command line) nothing is sent.

Purely additive: one new host service on `PluginScope`, one new contribution interface, two new optional block props and new classes.

## 1.222

ASK AN AI MODEL (WHIT-1631): `Ai\Models`, a host service that asks the model the workspace can use, through one interface over the Anthropic Messages API, the Google Gemini API and a Claude Code or Codex the operator runs on the server. A `Ai\ModelRequest` names a tier (`best`, `balanced`, `fast`) or a model id, the messages (`Ai\ModelMessage` of `Ai\ModelPart`s), the tools the model may ask for (`Ai\ModelTool`) and what the call is for; `ask()` answers an `Ai\ModelReply` (text, `Ai\ToolCall`s, a stop reason, `Ai\ModelUsage`), `stream()` hands `Ai\ModelEvent`s on as the model writes, `countTokens()` asks the provider's counter and `available()` says which providers can answer and whose key they would use. The workspace's own key comes first, then the operator's when the operator shares it, then the server's environment; keys never reach a plugin. Nothing runs a tool: tool calls come back to the caller, and anything with consequences still goes to a person through proposals or an agent's Off / Ask first / Allowed. Every call is counted for the workspace (migration 447). Refusals throw `Ai\ModelRefused` with stable reasons; `Testing\FakeModels` answers from a script.

Purely additive: one new host service, new classes and one new test helper.

## 1.221

A PLUGIN'S NUMBERS AS KPIS (design section 48 §4.1): `Contribute\WorkspaceMetrics` offers numbers a workspace can watch, each a `Metrics\Metric` with a key, a name and a description in English and Arabic, a unit (money, percent or number), whether more or less is better, and the permission of the data behind it. Core counts it every night for the workspace's week, month or quarter, keeps its values and targets, and shows the number only to people who hold that permission. `value()` is given a `Metrics\MetricRequest` (the workspace, the period in its own time zone, the branch, the currency) and answers a `Metrics\MetricValue`, or null when there is nothing to count; when it throws, the last number stays. The keys go under the plugin's namespace (`loyalty_plus.points_given`), and a metric is offered only where the plugin is on (WHIT-1511).

Purely additive: one new contribution interface and three new types; a plugin that doesn't implement it is loaded as before.

## 1.220

ONE CUSTOMER ACROSS WORKSPACES (design section 45 §5): `Customers\Consents`, a host service that says whether a customer agreed to a use of their data: `allows()` for the workspace the call runs in, `allowsOnPlatform()` for the platform that workspace owns. A workspace learns only what a person said to it; a person who never answered, or isn't a customer there, is a no. Purposes are `fulfil` (what the person's own orders need, from the order until 30 days after it ends, never a choice), `marketing` and `profile_share`, and a plugin's own, declared with `Contribute\ConsentPurposesInterface` as `Customers\ConsentPurpose`s with words in English and Arabic and a version; customers turn them on or off under Account. New events `customer.joined_platform` (in the owner's workspace, the first time a person becomes a customer of the platform's owner or one of its vendors) and `customer.consent.changed` (in the workspace it was given to), each with its `.async` twin. `Testing\FakeConsents` stands in for it. Core: `platform_customers`, `customer_consents`, My orders across vendors, the export (migration 434, WHIT-1593).

Purely additive: one new host service, one new contribution interface, new classes and four new event names.

## 1.219

MANIFEST JOBS CAN ACT AS THEIR PLUGIN (WHIT-1592): a plugin.json plugin's job class whose constructor's first parameter takes the plugin (`PluginInterface`, `ManifestPlugin`, the plugin's own class, or a union of them) is given the loaded plugin when `ManifestPlugin::getJobs()` builds it, so the job can pass it to `Jobs\PluginActor::act()` and write as the plugin itself. Before, every handler was built with no arguments, and a `new MyPlugin()` inside the job is refused as `not_loaded`.

Purely additive: a handler with no constructor arguments is built as before.

## 1.218

SALES ORDERS FOR PLUGINS (design section 31 §3.8): `Sales\SalesOrders`, a host service with which a till, an online shop or a booking plugin reads the workspace's sales orders (`list()` by status, contact, deal or quote; `get()` with its lines and how much is delivered and invoiced) and takes a new one (`create()`) as a person holding `sales_orders:write`. Core then reserves the goods at the place they ship from, and people deliver and invoice the order in parts on its page. Every order carries the caller's `externalRef` and is made once: the same reference again answers the order it made, with `SalesOrder::$repeated`. Refusals throw `Sales\SalesOrderRefused` with stable reasons. `Sales\SalesOrder` and `Sales\SalesOrderLine` are what it answers; `Testing\FakeSalesOrders` keeps the same promises in memory. New events `sales.order.created`, `sales.order.delivered`, `sales.order.invoiced` and `sales.order.cancelled`, each with its `.async` twin (WHIT-1584).

Purely additive: one new host service, new classes and eight new event names.

## 1.216

CONVERSATIONS ON A RECORD ACROSS WORKSPACES (WHIT-1594, MK10): `Chat\ObjectConversations`, a host service for a conversation about one of the workspace's records (an order first) with people from outside it. `open()` makes the one conversation for a record (or returns it), `addGuest()` adds the record's customer or another workspace's staff (a courier, a vendor), `removeGuest()` takes one out, `close()` ends it (guests keep reading for 30 days) and `find()` returns it. Guests read and write at `/api/me/conversations`. Refusals throw `Chat\ConversationRefused`. `Testing\FakeObjectConversations` stands in for it.

Purely additive: one new host service, one new exception and one new test helper.

## 1.215

PLUGIN JOBS ACT AS THE PLUGIN (WHIT-1592): `Jobs\PluginActor`, a host service with which a queued or scheduled job, which has no person behind it, writes as the plugin itself. `act($this, $role, fn (int $me) => ...)` hands the work the profile id to pass as `actingProfileId`: a service account named after the plugin, made the first time it acts in the workspace, holding `$role`, a role the plugin created. It may do exactly what that role holds there (the plugin's own permissions and the core ones an operator approved through `Contribute\CorePermissionRequestsInterface`); a write that needs more is refused as for a person. While the work runs, audit and history show the plugin (`actor_kind` `plugin`), not a person. Refusals throw `Jobs\PluginActorRefused` (`no_workspace`, `not_loaded`, `unknown_role`). `Testing\FakePluginActor` stands in for it.

Purely additive: one new host service, one new exception and one new test helper.

## 1.214

CONNECTORS TO OUTSIDE PRODUCTS (design section 46 §6.1, docs/design/46-connector-framework.md): `Contribute\PluginConnectorsInterface` offers `Connectors\Connector`s, the base every paid connector (HubSpot, Odoo, QuickBooks, calendars) builds on. A connector declares its sign-in (`OAuth2SignIn`, authorization code with PKCE, or `ApiKeySignIn` with the fields a person types), its `SyncJob`s (record type, direction, how often, a `Mapper`, who leads), and its `RateLimit` per connection and per product; it answers `account()`, `pull()` one `Page` of `OutsideRecord`s after a cursor, and `push()` one `OutboundRecord`, and throws `ConnectorException` (`signInNeeded`, `rateLimited`, `temporary`, `refused`) with a sentence admins can act on. Core keeps the connection and its encrypted secrets, refreshes tokens, runs the sync on the queue with cursors, retries and rate limits, links ids both ways (`external_links`), shows a first-sync preview a person accepts, stops echoes, deletes nothing across systems, and logs under Settings › Connections. Record types: `contact`. `Testing\FakeConnection` is a `Connection` in memory for a connector's own tests (WHIT-1583).

Purely additive: one new contribution interface, a new namespace of classes, and one new test helper.

## 1.213

WORKSPACE WEBHOOKS (WHIT-1579): `'public' => 'webhook'` on POST `/api/<slug>/webhooks/<name>/{key}` gives an outside service (a point-of-sale, a delivery app) an address of its own for ONE workspace. A workspace admin issues the key in Settings › Public forms and pastes the whole address into the outside service; the host resolves the workspace from that key alone before the handler runs and refuses a wrong, revoked or other plugin's key with the same 404. The handler reads the workspace from `Http\PublicWebhook::from($request)` and still verifies the sender's signature with that workspace's own secret. The keyless `'public' => true` webhook (WHIT-671) stays for a provider that sends every workspace's calls to one address.

Purely additive: one new value for `'public'` and one new class.

## 1.212

LOYALTY FOR PLUGINS (design section 45 §11.1): `Loyalty\Accounts`, a host service with which a plugin that scans a customer's code, or a till connection, does what the counter does: `find()` an account by its code however it is typed, `get()`, `forContact()`, `join()`, `earn()` stamps or points, `earnForSpend()` by the programme's rule and tier, `redeem()` a reward and `reverse()` by the caller's `externalRef`. Every write carries that reference and counts once: the same one again answers the entry it made with `Entry::$repeated`, and undoing again answers the same reversal. The ledger stays append-only. A person given as acting must hold `loyalty:write`; refusals throw `Loyalty\LoyaltyRefused` with the API's codes. `Loyalty\Account`, `Entry`, `Tier` and `Reward` are what it answers; `Testing\FakeLoyaltyAccounts` keeps the same promises in memory (WHIT-1576). New events `loyalty.earned`, `loyalty.redeemed`, `loyalty.reversed` and `loyalty.tier.changed`, each with its `.async` twin, told after every entry wherever it was written, never for a repeated reference (WHIT-1577).

Purely additive: one new host service, new classes and eight new event names.

## 1.211

CUSTOMER REFERRALS (design section 45 §11): `Loyalty\Referrals`, a host service with which a plugin reads a customer's referral code (`codeFor()`), who they invited and who invited them (`forContact()`, `find()`, as `Loyalty\Referral`) and whether the workspace runs referrals (`enabled()`). New event `referral.qualified`, with its `.async` twin, when a friend a customer invited buys for the first time; core then gives both perks or waits for a person. `Testing\FakeReferrals` stands in for it. Core: invite a friend by link, WhatsApp or QR code, perks as loyalty entries or coupons, fraud guards and a report (migrations 420 and 421, WHIT-1551).

Purely additive: one new host service, one new event and new classes.

## 1.208

A MENU BROUGHT IN WITH ITS SECTIONS AND ADD-ONS (design section 45 §6.8): two host services beside `Catalogue\Listings`, so a plugin that imports a menu from a till no longer brings it in flat. `Catalogue\Sections` lists, makes, renames, moves and deletes the menu's headings (`Catalogue\Section`); `Catalogue\AddOnGroups` does the same for the shared groups of choices (`Catalogue\AddOnGroup` with its `Catalogue\AddOn`s), whose `choices` are replaced as a whole list. Writes act as a person with `catalogue:write` and do what the routes do; refusals are `CatalogueRejected`. A listing is attached as before, with `category_id` and `addon_group_ids` on `Listings::create()` and `update()`. `Testing\FakeSections` and `Testing\FakeAddOnGroups` keep them in memory, and `Testing\FakeListings::useSections()` and `useAddOnGroups()` make a fake listing's ids count as on the host (WHIT-1578).

Purely additive: two new host services, new value classes, fakes and two new methods on a fake.

## 1.204

COUPONS FOR ONE CUSTOMER (design section 45 §6.2): `Promotions\CouponIssuer`, a host service with which a plugin or a core feature gives one person a coupon of their own, for a referral, an apology or a birthday: `issue(NewCoupon)`, `revoke()` for a refund and `find()`, each by what earned it (`sourceType`, `sourceId`), which makes one coupon at most. `Promotions\NewCoupon` says how much comes off, until when and whether once; `Promotions\IssuedCoupon` is the coupon as it stands. It takes money off through `Promotions\Promotions` like any coupon, for its customer only: `Promotion::$forProfileId` and `Promotion::isFor()`, and `PromotionRejected::NOT_A_CUSTOMER`. `Testing\FakeCouponIssuer` works with `Testing\FakePromotions`, which gains `remove()`. Core: the customer sees theirs in their area, and people with `promotions:issued:read` see who was given which (migration 419, WHIT-1552).

Purely additive: one new host service, new classes, one new constant and one new field with a default.

## 1.202

ROW-LEVEL DATASETS IN THE DATA FEED (design section 43 §4.4, DF.4): `Contribute\FeedDatasets` offers core a plugin's `Feed\Dataset`s, each an OData entity set that Power BI, Excel and other BI tools read through the workspace's feed, named under the plugin's namespace (`loyalty_plus_Rewards`). A dataset declares its name, labels, permission and typed `Feed\Field`s; core adds `id`, `updated_at` and `deleted`, parses `$filter` into `Feed\Condition`s, and asks for one keyset page at a time with a `Feed\Request`. `Testing\FeedDatasetContractTestCase` checks yours. A plugin's `WorkspaceReports` reports are in the feed already, flattened (WHIT-1554).

Purely additive: one new optional interface, one interface a plugin's dataset implements, three value classes and a test kit.

## 1.201

A PLUGIN'S LOYALTY CARDS REACH CUSTOMERS' WALLETS (design section 45 §11, MK.29): `Contribute\PluginWalletPassIssuersInterface` offers core a plugin's `Loyalty\WalletPassIssuer`. Core shows customers the wallets a workspace has set up, and tells the issuer from a background job when a balance, a programme or its rewards change. `Loyalty\WalletPassServer` is an issuer whose wallet calls back: core gives it a public address under `WalletPassServer::PATH`, where a phone fetches its card and asks for the latest one. `Loyalty\WalletPass::$programId` says which cards belong to the same programme (WHIT-1525).

Purely additive: two new optional interfaces and one new field with a default.

## 1.200

SELLING FOR A WORKSPACE (design section 45 §4.3): `Billing\SellerCheckout`, an optional interface beside `Billing\BillingPortal`, for a subscription whose money is a workspace's and not the installation's: a platform's plans, sold by its owner to its vendors. `sellerIsReady()`, `priceRefForSeller()`, `startCheckoutForSeller()` and `endForSeller()`, which stops a subject from renewing. Its subjects are `platform-…`; `accessFor()` and `verifyNotification()` answer for them as for any other, and `Billing\AccessRefresh` takes them too. Core: what a vendor pays its platform (migration 413, WHIT-1519).

Purely additive: one optional interface. A portal without it is never asked to sell for anyone but the installation.

## 1.199

LOYALTY CARDS IN A PHONE'S WALLET (design section 45 §11, MK.29): the contract `Loyalty\WalletPassIssuer` for Apple Wallet and Google Wallet, with `WalletPass` (what a customer's card shows), `WalletPlace` (a shop, near which the phone may show it) and `WalletPassException`. `Testing\FakeWalletPassIssuer` stands in for a wallet, and `Testing\WalletPassIssuerContractTestCase` checks yours. Core has no issuer and calls none yet. Core: stamps, points, tiers and rewards for one workspace, handed over at the counter (WHIT-1522).

Purely additive: one new contract and its test kit.

## 1.198

MARKETPLACES (design section 45 §4.4, §4.5): `Platform\Platforms`, a host service that says which platform the workspace the call runs in is on (`Platform\Membership`) or owns, reads a rule as it is or was, the commission of a vendor, and what a vendor's plan limits; refusals throw `Platform\PlatformRefused`. Five optional interfaces in `Contribute` for what a plugin adds to a platform while it is on in the owner's workspace: `PlatformRulesInterface`, `PlatformSignupInterface` (questions when a workspace applies) and `PlatformCategoryFieldsInterface` (both of `Platform\PlatformField`), `PlatformReportsInterface` (`Platform\PlatformReport`) and `PlatformScreensInterface`. New events `platform.vendor.applied`, `approved`, `refused`, `suspended` and `left` and `platform.rule.changed`, each with its `.async` twin, and the veto `platform.vendor.approving`; all of them run in the workspace that owns the platform, whoever acted. `Testing\FakePlatforms`: the service in memory, for plugins' tests. Core: the API of platforms and their vendors, sign-up with a form, and both sides in Waiting for you (migration 407, WHIT-1519).

Purely additive: one new host service, five optional interfaces, new events and new classes.

## 1.197

PROMOTIONS (design section 45 §6.2, §6.6): `Promotions\Promotions`, a host service from the container, says what a workspace's coupons and offers take off a basket, counts them as used when it is bought and frees them when it is cancelled, safely when many people use the last ones at once. `Promotions\PromotionRules` is the arithmetic, the same one core uses: at most one promotion takes money off and one pays for delivery, whichever takes most off. A code that doesn't count says why with a stable reason (`Promotions\PromotionRejected`). `Contribute\PromotionConditionsInterface` and `Promotions\PromotionCondition` add a condition of your own, such as only for members. `Testing\FakePromotions` for a plugin's tests (WHIT-1520).

Purely additive: one new optional interface, one new interface only the host implements, one a plugin's condition implements, and new classes.

## 1.196

CATALOGUE AND OPENING HOURS (design section 45 §6.1, §6.6, MK.8, MK.9): `Catalogue\Listings`, a host service from the container, reads what a workspace sells, says what one choice costs now with its add-ons, and adds or changes a listing as a person who may. `Contribute\ListingPricingInterface` and `Catalogue\ListingPricing` let a plugin price a listing its own way, such as by the day. `Catalogue\PriceCalculator` is the arithmetic, the same one core uses; refusals throw `Catalogue\CatalogueRejected` with a stable reason. `Hours\OpeningHours` reads the hours of the workspace, a branch or a listing as an `Hours\Schedule`, a value that answers open now, closes at and opens next in its own time zone, past midnight and through clock changes. Events `catalogue.listing.transitioning` (may be refused), `catalogue.listing.transitioned` and `catalogue.listing.published`, the last two with `.async` twins. The states subject `listing` (1.195) is the first a plugin can add states to. `Testing\FakeListings` and `Testing\FakeOpeningHours` for a plugin's tests (WHIT-1520).

Purely additive: one new optional interface, two new interfaces only the host implements, one a plugin's rule implements, new classes and five new event names.

## 1.195

STATE MACHINES (design section 45 §6.4, MK.10): `Contribute\StateMachineExtensions`, states and steps a plugin adds to a kind of core record, under its own namespace and permissions, as a detour on a step core has; `States\StateMachines`, a host service from the container, reads the machine as the workspace has it, a record's state, the steps a person may take and its history, and takes a step as a person, or as a job when the step is automatic. `States\Machine`, `State`, `Step` and `StateChange` are what it answers; refusals throw `States\StateRejected` with a stable reason. Every step may be refused by the record's own rule or by a listener to `<event>.transitioning`, and is told as `<event>.transitioned` with an `.async` twin. `Testing\FakeStateMachines` keeps the same rules in memory for a plugin's tests. Core: one append-only history, `state_changes`, for every subject (WHIT-1520).

Purely additive: one new optional interface, one new interface only the host implements, and new classes.

## 1.194

PLATFORM TABLES IN THE ISOLATION KIT (design section 45 §4.1): `Tenant\TenantTableRegistry` takes the tables a platform's owner reads across its vendors, through `withPlatformTable()` with one of `PLATFORM_ROOT`, `PLATFORM_ROWS` and `VENDOR_ROWS`, and answers `platformKind()` and `platformTables()`. On those tables `platform_id = :platform_id` is a scope, checked for each table in a statement that is fixed text in plain SQL; everything else is refused. On every other table it scopes nothing, as before. A plugin can list its own tables and never one of the host's. `Platform\PlatformRule`: one typed rule of a platform, with its default, limits and labels in English and Arabic. Core: platforms, their rules, plans, categories and vendors (migration 406, WHIT-1519).

Purely additive: an optional constructor parameter, new methods and constants, and one new class. A registry without platform tables scans as it did, but for one fix: a line break written as `\n` in a double-quoted string now separates two words, so `"SELECT *\nFROM contacts"` with no scope is found.

## 1.193

PAYMENT GATEWAYS (design section 45 §7, MK.12): `Contribute\PluginPaymentGatewaysInterface` gives workspaces a way to take their customers' money, one `Payments\PaymentGateway` per provider: ask for a payment, capture now or later, void, refund, read where it is, and verify the provider's notifications. Host service `Payments\GatewayNotifications` for a gateway with an address of its own. Events `payment.authorised`, `payment.captured`, `payment.failed` and `payment.refunded`, each with its `.async` twin. `Testing\PaymentGatewayContractTestCase` checks a gateway and `Testing\FakePaymentGateway` stands in for one. Core: cash, Money › Takings, and booking deposits taken or reserved through the gateway a workspace chose (WHIT-1518).

Purely additive: new types and four events. `PluginBookingPaymentInterface` works as before.

## 1.192

CONTACT EVENTS (design section 46 §4): `contacts.contact.created` and `contacts.contact.updated`, each with its `.async` twin, when a contact is added or changed by a person, an import, a plugin or a converted lead. Core: outgoing webhooks, which tell other programs about a declared list of events, signed the Standard Webhooks way (WHIT-1505).

Purely additive: two new events.

## 1.191

COMMANDS IN TEAM CHAT (design section 47 §6): `Contribute\PluginChatCommandsInterface`, a plugin's own `/commands`, each with a name, a description and a hint in English and Arabic, one of the plugin's permissions and a POST route of its own under it. Core calls the route as the person with what they typed (`text`, `chat_id`, `thread_root`) and shows the answer to them only; with `share` they can send it to the chat as their own message. Core: `/task`, `/remind`, `/poll`, `/away` and `/meet` (WHIT-1503).

Purely additive: one new optional interface.

## 1.190

QUESTIONS BEFORE A PROPOSAL (design section 44 §12 P6): a proposal template has `questions` (`Proposals\Catalog::catalog()`), each with one or several answers that add options or take them out. `Proposals\Proposals::createDraft()` takes `answers` with a `template_id` (question key => the keys of the chosen answers), and `get()` answers them as `setup`. New event `proposals.setup.answered`, with its `.async` twin, when a customer answers from a link they were sent and a draft is made. Core: `prop_setup_links`, and a public page without an account (WHIT-1488).

Purely additive: one new event, one optional input and two new fields in answers.

## 1.189

THE WORK AFTER A CUSTOMER ACCEPTS (design section 44 §9.2, §11, PQ.17, PQ.22): new event `proposals.phase.delivered`, with its `.async` twin, when a person marks an accepted phase as delivered. `Proposals\Calibration::project()` also answers each option's Taskaat task (`taskaat_task_ref`). Core: the share of a phase paid on accepting and the rest on delivery, as two draft invoices; a Taskaat project with a section per accepted phase and a task per option; change requests to an accepted proposal; the running costs of the first 24 months, with the smallest size that fits what is expected (WHIT-1486).

Purely additive: one new event and one new field in an answer.

## 1.188

ESTIMATES THAT LEARN FROM FINISHED WORK (design section 44 §7, §8, PQ.11-PQ.14): `Proposals\Calibration`, a host service from the container, reads the options with enough finished work, each with its default hours, the median, lowest and highest logged hours and a suggested default (`options()`), and one proposal's accepted options with estimated and logged hours (`project()`). Reads only: a person makes suggested hours the default. New event `proposals.rate.proposed`, with its `.async` twin, when the monthly look finds the hourly rate has moved more than 5% and one waits for a person. Core: the rate worked out from the books' running costs and billable hours with its working kept, `prop_hour_suggestions`, a time code per accepted option, and report sources for logged time, proposals sent and estimated against logged hours (WHIT-1484).

Purely additive: one new interface only the host implements and one new event.

## 1.187

PROPOSALS TO CUSTOMERS (design section 44 §5, §7, §10, PQ.5-PQ.9, PQ.13, PQ.19-PQ.21): `Proposals\Proposals`, a host service from the container, drafts a proposal from a template, an earlier one or a catalog (`createDraft()`, idempotent by your `externalRef`), picks options with what they need (`addItems()`), reads what it costs (`price()`, `get()`, `list()`) and sends it as one quote per phase (`send()`), as a person with `proposals:write`. Core works out every price: the hourly rate, shared work charged once, credits for earlier paid work, yearly care and tax. New events `proposals.proposal.sending` (veto), `proposals.proposal.sent`, `proposals.phase.accepted`, `proposals.phase.declined` and `proposals.rate.approved`, the last four each with their `.async` twin; `ProposalsRejected::FORBIDDEN`. Core: `prop_rates`, `prop_proposals`, `prop_proposal_items`, `prop_phase_quotes`, `prop_credit_uses`, `sales_quotes.proposal_id`, and routes under `/api/proposals` (WHIT-1479).

Purely additive: one new interface only the host implements, one new constant and five new events.

## 1.186

THE PROPOSAL CATALOG AND PRICE BOOK (design section 44 §4, §9, PQ.3-PQ.5, PQ.15-PQ.17): `Proposals\Catalog`, a host service from the container, reads the workspace's proposal catalogs (`catalogs()`), one catalog with its groups, options (each with its current published version) and templates (`catalog()`), and any option version (`version()`); `Proposals\PriceBook` reads the provider price book with each price's source, checked day, `stale` and `missing_price` (`entries()`, `entry()`). Refusals throw `Proposals\ProposalsRejected`. New events `proposals.option.published` and `proposals.price.checked`, each with its `.async` twin. Core: `prop_catalogs`, `prop_groups`, `prop_options`, `prop_option_versions` (a published version never changes), `prop_option_links`, `prop_templates`, `prop_price_entries`, `prop_price_checks` (append-only), `prop_option_costs`, routes under `/api/proposals`, permissions `proposals:read`, `proposals:write`, `proposals:catalog` and `proposals:rates` (WHIT-1472).

Purely additive: two new interfaces only the host implements, one new class and two new events.

## 1.185

THE TIME LOG (design section 44 §6, PQ.10; owner, 2 Dec 2026, Q2: a minimal core time log): `Time\TimeEntries`, a host service from the container, logs the acting person's own minutes on a day against a time code as a person with `time:log` (`log()`, idempotent by your `externalRef`; a day holds at most 24 hours, a closed code takes no new time), reads a person's entries between two days (`forPerson()`) and the workspace's open codes (`codes()`), as `Time\TimeEntry`; refusals throw `Time\TimeRejected` with a stable reason. New event `time.entry.logged`, with its `.async` twin. Core: `time_codes` and `time_entries`, routes under `/api/time` (codes, entries, a timer, a summary per person and per code), permissions `time:log` and `time:read:all` (WHIT-1466).

Purely additive: one new interface only the host implements, two new classes and one new event.

## 1.184

REOPENING A YEAR (design section 32 §3.4): new event `accounting.year.reopened`, with an `.async` twin, when an owner of the workspace reopens a closed year: its closing entry is reversed by a mirror entry dated the same day, the year is open again and its months go back from locked to closed. The payload carries the closing entry reversed, the reversal and the reason. Core: `POST /api/accounting/years/{id}/reopen` (owners only, audited), and closing the year again posts a new closing entry (WHIT-1462).

Purely additive: one new event and its async twin.

## 1.183

WORKSPACE REPORTS (design section 32 §8, §10.3): `Contribute\WorkspaceReports` adds money reports to the workspace's Reports. Core binds at most one from the container and lists its reports beside core's own (profit and loss, balance sheet, cash flow, who owes you, whom you owe, trial balance), which come through the same point: each is listed by `GET /api/reports`, printed to PDF through the report document and written to Excel by `GET /api/reports/{source}/spreadsheet`. A report answers an `Accounting\ReportSheet` (columns typed text, number, amount or date; amounts as exact decimals) for an `Accounting\ReportQuery` (dates, a branch, and for aged reports the basis: due date or invoice date). Core: the branch picker on Money › Reports and aged reports by invoice date (WHIT-1461).

Purely additive: one new interface a plugin may implement and two new value objects.

## 1.182

PIPELINE REPORTS (design section 42 §9, §11.1): `Crm\PipelineReports`, a host service from the container, reads the figures Sales › Reports shows, in the workspace the call runs in: open deals per stage (`byStage()`), the forecast by expected close month (`forecast()`) and the win rate in a period (`winRate()`), as plain arrays with money per currency, never added across currencies. Reads only. Core: Sales › Reports (pipeline by stage, forecast, win rate, lost reasons, sales cycle, stage conversion, activity, leads) under `/api/crm/reports/{key}` with CSV, the dashboard card, the going-quiet notice, the `crm.deal_won` route subject and the Sales assistant preset (WHIT-1459).

Purely additive: one new interface only the host implements.

## 1.181

LEADS (design section 42 §5, CR.3-CR.5; owner, 1 Dec 2026, Q1: a separate Leads list): `Crm\Leads`, a host service from the container, captures a lead as a person with `leads:write` (`capture()`, idempotent by your `externalRef`, with where it came from), reads and lists them (`get()`, `list()`), converts one into a contact, a company and a deal (`convert()`, a deal needs `deals:write` too) and marks one not a fit (`disqualify()`), as `Crm\Lead`; possible duplicates by email or mobile come back on the lead, never merged. New filter hook `crm.lead.converting` (veto with `HookVetoException`; the caller gets 409) and events `crm.lead.created`, `converted` and `disqualified`, each with its `.async` twin. Core: `crm_leads`, routes under `/api/crm/leads`, activities on a lead (a call, email or meeting marks it contacted), and its activities moving to the deal and the person when it converts (WHIT-1457).

Purely additive: one new interface only the host implements, one new class, one new filter hook and three new events.

## 1.180

ACTIVITIES ON DEALS AND CONTACTS (design section 42 §8, CR.22-CR.23): `Crm\Activities`, a host service from the container, logs a note, call, email, meeting or task on a deal or a contact as a person with `deals:write` (`log()`), plans a next step when `due_at` is given, marks one done (`complete()`), and reads them (`get()`, `forDeal()`), as `Crm\Activity`. New event `crm.activity.logged`, with its `.async` twin. Core: `crm_activities`, the timeline of a deal or a contact (activities, stage changes, quotes, invoices and bookings), a deal's quotes and invoices, and due next steps and accepted quotes in Waiting for you (WHIT-1455).

Purely additive: one new interface only the host implements, one new class and one new event.

## 1.179

THE SALES PIPELINE (design section 42, CR.7-CR.17; owner, 1 Dec 2026, "Accept all"): two host services from the container, in the workspace the call runs in. `Crm\Pipelines` reads the workspace's pipelines with their open stages (`Crm\Pipeline`, `Crm\Stage`), the default pipeline and the lost reasons. `Crm\Deals` lists and reads deals (`Crm\Deal`) and adds, changes, moves, wins, loses and reopens them as a person with `deals:write`, through exactly what the routes under `/api/crm/deals` do, including the workspace's own-deals-only switch; refusals throw `Crm\CrmRejected` with a stable reason. New filter hooks `crm.deal.stage_changing` and `crm.deal.closing` (veto with `HookVetoException`; the caller gets 409), and events `crm.deal.created`, `updated`, `stage_changed`, `won`, `lost`, `reopened` and `owner_changed`, each with its `.async` twin. Core: pipelines, stages, lost reasons and deals under `/api/crm`, the append-only record of every stage change, and companies inside contacts (`kind`, `company_id`) (WHIT-1451).

Purely additive: two new interfaces only the host implements, four new classes and new event names.

## 1.178

MONEY REPORTS AND CLOSING: `Accounting\Reports` gains `profitAndLoss()` (income, cost of sales, gross profit, running costs and net profit for the dates, each year's closing entry left out), `balanceSheet()` (what we own, what we owe and owners' money at a date, with this year's profit until the year closes) and `cashFlow()` (money in and out of cash and bank by month, moves between them left out), each a new `Accounting\ReportTable` of `Accounting\ReportRow`s. New event `accounting.year.closed`, with an `.async` twin, when a person closes a year: one closing entry moves its income and costs to Profit kept from past years and its months are locked. Core: the reports, the Money Overview, the month-end checklist and year close on the API (WHIT-1318 A5, design section 32 §3.4, §8).

Purely additive: three new methods on Accounting\Reports, which only the host implements, two value objects and one event.

## 1.177

DEPOSITS (design section 39 §9.3, AP.26; owner, 25 Nov 2026, "Accept all"): `Calendar\BookingQuote` gains `depositMinor`, the deposit core asks for: the service's deposit (none, a fixed amount or a percentage of the price), or the one the workspace's policy requires of a customer who missed often, in the booking's currency, or null for none. A payment step that takes deposits asks for exactly that amount. `Calendar\BookingDepositRefunds`, optional and implemented by the same object as the `BookingPaymentStep`, refunds a deposit (`refund(DepositRefund): string`, the provider's reference) when a person with `calendar:manage` presses Refund; core never refunds on its own, and records who did it in the audit log. Core: deposits per service, `deposit` on each booking (due, paid, kept, to refund, refunded or applied, worked out from the booking), `POST /api/calendar/bookings/{id}/deposit/refund`, the cancellation policy on the booking and manage pages, and the booking widget (WHIT-1445).

Purely additive: one new optional constructor argument (last, default null), one new optional interface and one new class. Existing payment steps are unchanged.

## 1.176

TEMPLATE ORDER (design section 40 §4; the owner's order of 17 Nov 2026): a workspace template may give `order`, a whole number from 1 to 9999, and core shows the cards lowest first. Templates without one come after, by English name, so a third-party template falls in after Whity's own; Start blank stays last. A template built on another (`extends`) has its own `order`, not its parent's. Whity's seven templates use 10 to 70 in the owner's order (coffee house, study house, meeting rooms, salon, clinic, bakery, car dealership), whichever plugin each comes from now (WHIT-1436).

Purely additive for plugins: a new optional manifest key (an older host refuses a manifest with it, so require `^1.176`).

## 1.175

DID THEY COME (design section 39 §4, AP.3, AP.8; owner, 25 Nov 2026, "Accept all"): `Hooks\Events::CALENDAR_ATTENDANCE_MARKED` (`calendar.attendance.marked`, with its `.async` twin) fires after a booking is marked as came or didn't come, or the mark is cleared, by a person or by Whity at the end of the day. Payload: `tenant_id`, `id` (the booking), `profile_id`, `service_id`, `attendance` (`attended`, `no_show` or null), `previous`, `auto` and `acting_profile_id` (null for Whity). Core: `calendar_bookings.attendance` and `cancel_kind`, `POST /api/calendar/bookings/{id}/attendance`, `GET /api/calendar/attendance` and `/attendance/unmarked`, `GET /api/calendar/customers/attendance` and its reset, and the `calendar:reports` permission (WHIT-1427).

Purely additive: one new event. No existing interface changes.

## 1.174

SCREENS FOR A WORKSPACE'S CUSTOMERS (design section 41 §9, CA.17–CA.19; owner, 25 Nov 2026, "Accept all (Recommended)"): `Contribute\PluginCustomerScreensInterface::getCustomerScreens()` puts a plugin's `blocks` or `embed` screens in the customer area at `/@handle`, as a tab (`placement: tab`), a card on Home (`home`, blocks only) or a page reached from a link (`page`), with an optional `count`. A screen needs one of the plugin's customer-grade permissions (`PluginCustomerPermissionsInterface`), and a customer sees it only while they hold it. Deny by default: the area calls plugins only with a five-minute customer token bound to the workspace in the address, and that token opens only routes declared `'customer' => true` in `getRoutes()` (which needs a `requiredPermission` and cannot be public or a service route); every route a customer screen reads or writes must be one of those. On a customer route `Http\CustomerCall::from()` gives the customer's profile, workspace and contact ids, set by the host, so a plugin scopes its queries by them; staff calling it keep their usual permission checks and get no `CustomerCall`. `Testing\CustomerIsolationTestCase` (`customerRequest`, `assertNotYours`, `assertYours`, `assertNeedsACustomer`) checks that one customer never gets another's records. Core: `GET /api/customer-area/{handle}/x/{screen}` and `POST …/x/{screen}/token`, plugin tabs in the area's tabs and Home cards (WHIT-1424).

Purely additive for plugins: one new optional interface, one new optional route key (an older host ignores both), and new classes. Sessions calling plugin routes are unchanged.

## 1.173

DESKTOP DATA SYNC: `Contribute\PluginSyncResourcesInterface`, optional, names the route paths a plugin serves through `Sync\SyncController` (`getSyncResources()` returns `/api/...` paths such as `/api/demo-catalog/items`). Whity Desktop runs the same plugin on the person's computer and relays each declared resource both ways between the device and the workspace through the sync wire contract the controller already speaks: the changes feed, idempotent create on `clientUuid`, optimistic update and delete, tombstones; a row changed on both ends is parked for a person to resolve. On the server the declaration does nothing. DemoCatalog declares its items (whity-desktop ADR 0001, decision 4) (WHIT-1422).

Purely additive: one new optional interface. No existing interface changes.

## 1.172

WORKSPACE TEMPLATES, PART 3 (design section 40 §3.3; owner, 25 Nov 2026, Q1 "Review routes now"): a template's `pipelines` (up to 5) are review routes in Flows for its forms. Each names its form (`for.form`) and its stages in order (up to 8); a stage names one of the template's roles by key and may turn off sending back (`sendBack: false`). People are never named, and there is no stage by permission, as Flows routes by role. Applying makes a route template through core's route-template API as the person, one decision stage per stage for the people holding its role, and sends the form's answers through it when the form has none yet; a route the person chose stays. Without `route_templates:write` the pipeline is skipped with the reason. Pipelines compose by key like the other lists (`remove.pipelines` drops one, an extension may add one), and "Use the template's version" of a pipeline makes a new route, named with the template's version, and moves the form to it only while the form still uses the route the template made. `WorkspaceTemplateValidator::pipelineErrors()` checks one; `FakeWorkspace` keeps `routes`, and `assertUpgradeKeepsData()` checks them too (WHIT-1419).

Purely additive for plugins: a new optional manifest key (an older host refuses a manifest with it, so require `^1.172`) and new methods on classes.

## 1.170

WORKSPACE TEMPLATES, PART 2 (design section 40, decisions WT.2-WT.4): a template builds on another with `extends` (merged by key, at most three levels; `remove` drops parent items, `hidesParent` hides the parent's card) and says what each version added in `changes`. `Contribute\PluginWorkspaceTemplateExtensionsInterface` lets a plugin add pieces (services, roles, forms, documents, examples, setup steps, card lines) to another plugin's template and to every template built on it; an extension only adds, and one that would break the template is left out. `Templates\TemplateComposer` builds what a workspace is offered and lists each composed template's `parts` with their versions; `WorkspaceTemplateValidator::extensionErrors()` checks an extension, and a template that `extends` may point at its parent's services and contacts. `plugin.json` declares templates and extensions as files (`workspaceTemplates`, `workspaceTemplateExtensions`), which `Manifest\ManifestPlugin` reads, so a template plugin needs no PHP. The engine records every part's version and fingerprints each item it makes; an item the template has changed since is reported `changed` and left alone, and `TemplateEngine::adopt()` applies the template's version to that one item when the person asks, deleting nothing. An update adds no examples the person removed. `TemplateLedger` gains `setFingerprint()` and items carry `fingerprint`; only the host and `MemoryLedger` implement it. The test kit adds `composed()`, `assertExtends()` and `assertExtension()`. Core: `GET /api/workspace/templates` lists `update` on a chosen card, `POST /api/workspace/templates/{key}/items/{part}/{item}/adopt`, apply adds examples by default only the first time, and migration 359 adds `workspace_template_items.fingerprint` (WHIT-1413).

Purely additive for plugins: new optional manifest keys (an older host refuses a manifest with them, so require `^1.170`), one new optional interface, new classes, and a method on an interface only the host and the SDK implement.

## 1.169

WORKSPACE TEMPLATES, PART 1 (design section 40): the engine that applies a workspace template moves from core into the SDK as `Templates\TemplateEngine`, working only through `Setup\WorkspaceSetup` and a new `Templates\TemplateLedger` (what each run made, and since this minor the version of each part it applied). Core's applier is a thin wrapper over it, so its rules are unchanged: add what is missing, never overwrite, never delete, never bring back what the person deleted, no more permissions than the person holds, each part fails alone. Each run now also reports every item with what happened to it (`add`, `keep`, `done`, `left`, `skip`). `Templates\DryRunWorkspaceSetup` and `Templates\MemoryLedger` plan without changing anything: core's new `POST /api/workspace/templates/{key}/preview` runs the same engine over them. Template authors test their manifests with `Testing\WorkspaceTemplateTestCase` (`assertTemplateValid`, `applyTemplate`, `assertIdempotent`, `assertUpgradeKeepsData`) against `Testing\FakeWorkspace`, a workspace in memory. `Templates\TemplateMoney` reads a price in the currency's own decimals (CU.1). Core migration 358 adds `workspace_template_parts` (WHIT-1409).

Purely additive: new classes and one new interface that only the host and the SDK's own ledger implement. No existing interface or manifest key changes.

## 1.168

ONE ENTRY POINT FOR PLUGIN FRONTENDS (decision D8, step 5d): the `@whity/ui` subpaths that nothing outside the package imports (the `editor/*` building blocks of `editor/doc-editor`, and `agent-run-status`, `beta-warning`, `collapsible`, `color-card`, `menu-bar`, `switcher`, `time-picker`, `top-nav`), and the root entry and `/expressions` of `@whity/features`, are marked internal in each package's README and changelog. A plugin frontend takes blocks, the client and test helpers from `@whity/plugin-sdk`. The entries stay in `exports` and leave at each package's next major (WHIT-1394) (WHIT-1396).

Purely additive: no SDK class, block, prop or `exports` entry changes.

## 1.167

DESKTOP HARDWARE: `Contribute\PluginDesktopCapabilitiesInterface`, optional, names the hardware a plugin uses when it runs inside Whity Desktop on the person's computer: `getDesktopCapabilities()` returns `<driver>.<operation>` strings such as `printer.list` and `printer.print`. The desktop app binds the plugin's hardware handle to exactly that list, and the person sets each capability to Off, Ask first or Allowed on their device; under Ask first the call becomes a proposal that runs on approval. On the server the declaration does nothing (whity-desktop ADR 0001, decision 3a) (WHIT-1401).

Purely additive: one new optional interface. No existing interface changes.

## 1.166

ONE COPY OF THE BLOCK TYPES (decision D8, step 5b): the web app takes its block and feature types and its page walker from `@whity/plugin-sdk` instead of keeping its own copies. `web/lib/plugin-features.ts` re-exports the package's types, and `web/lib/api/fetch-all-pages.ts` walks pages with the package's `walkPages`. The types the app renders plugin screens with are now the ones the compiler checks against `BlockContract`, so a plugin built with the package and the app read one contract. The desktop template keeps its copy until the package is published (WHIT-1393) (WHIT-1395).

Purely additive: no SDK class, block or prop changes.

## 1.165

THE FRONTEND PACKAGE (decision D8): `@whity/plugin-sdk`, a workspace package at packages/plugin-sdk whose version is this SDK's (1.165.0). It holds the block contract generated from `Frontend\Blocks\BlockContract` by `php scripts/plugin-sdk-contract.php` (each block type, its child slots, its props with their kind, whether they are required and their allowed values, the tree limits and `SDK_VERSION`); the block types, moved from the web app and checked against that contract by the compiler; a typed `block()` builder; `createPluginClient()` for a plugin's own routes; `fetchAllPages()`; one `LocalizedText` with `resolveText()` and `normalizeText()`, which behave like `I18n\LocalizedText`; and test helpers. It is not published yet: npm packages go out with a release (WHIT-1392).

`fileInput` declares the `encoding` prop (`base64`), which the web renderer has read since WC-318 but the contract never listed. The validator now refuses a value other than `base64`.

Purely additive: one optional declared prop and a new package. No plugin used `encoding`.

## 1.164

EVENT CATALOGUE: `Hooks\EventCatalogue` gives each of the 206 published events its kind (`observe`, `filter`, `veto`, `queued`, and `vetoable` for a filter that may also refuse), the payload keys it documents, its `.async` twin and the SDK minor it arrived in, as a `Hooks\EventInfo` (`EventCatalogue::get()`, `all()`, `names()`). The event tables in docs/wiki/HOOK_SYSTEM.md are generated from it by `php scripts/hook-catalogue.php`, and core's `EventCatalogueTest` fails when an event has no entry, an entry contradicts itself, the filters differ from the events core reads back, or the page is stale. `since` for events older than 1.164 was reconstructed from this changelog and may be later than the event really is (WHIT-1390).

Renames wait for 2.0: no event is renamed, and `EventInfo::$renamedFrom` (an event's earlier name) is null for every event, ready for when a rename lands.

Purely additive: two new classes.

## 1.163

PLUGIN.JSON SCHEMA, PART 1 (decision D4): `plugin.json` also declares `settings`, `notifications`, `jobs` (a handler `class`, an optional cron `schedule`, `submittable`), `dashboard`, `onboarding`, `contactFields` and `themes` (theme files inside the plugin), each in the shape its PHP interface returns. `Manifest\ManifestValidator` checks them through the new `Manifest\SettingsValidator`, `Manifest\NotificationTypesValidator`, `Manifest\JobsValidator`, `Manifest\OnboardingValidator` and `Manifest\ThemeFilesValidator`, and the existing `DashboardValidator` and `ContactFieldValidator`; `resources/plugin-manifest.schema.json` describes them. `Manifest\ManifestPlugin` now implements the matching interfaces and answers each from the file, empty when the file says nothing. Core's `whity-cli plugin validate <dir>` checks a manifest offline, theme files included (WHIT-1389).

Purely additive: new optional manifest keys, new validators, and new interfaces on the abstract `ManifestPlugin`, whose answers are empty unless the manifest declares the part.

## 1.162

THE CHANGELOG MOVES HERE (decision D7): this file replaces the version ledger that was the docblock of `Sdk`, and the 640-line assertion message in core's `SdkPackageContractTest` that repeated it. `Sdk::VERSION` and this file's top entry are checked against each other, and the entries against their order, by `scripts/ci-sdk-version-collision.php`; `scripts/sdk-coverage.php` reads its minors from here (WHIT-1388).

Purely additive: no contract changes, only where the history is written.

## 1.161

THE 2.0 NAMES, ADDITIVELY: every contribution point also has its 2.0 name in `Whity\Sdk\Contribute\` (`Contribute\PluginDashboardInterface`, `Contribute\PluginSettingsInterface`, `Contribute\PluginTablesInterface` and the rest), a `class_alias` of the old name, so the two are one type and a plugin may implement either. `PluginMcpInterface` is `Contribute\PluginMcpPromptsInterface`, since it declares prompts only, and `Testing\TenantIsolationConformanceTestCase` is `Testing\WorkspaceIsolationConformanceTestCase` (D6). The old names are `@deprecated` and keep working through 2.0.x. The plugin context gives the explicit-workspace services without their workspace argument (D2): `Context\PluginScope::contacts()`, `timeOff()`, `away()` and `bookings()`, returning `Contacts\WorkspaceContacts`, `Calendar\WorkspaceTimeOff`, `Delegation\WorkspaceAway` and `Calendar\WorkspaceBookings`, with the service names `contacts`, `timeOff`, `away` and `bookings` for `Context\Service` (WHIT-1387, docs/wiki/Plugin-SDK-2.0-Plan.md).

Purely additive: 42 aliases, four new interfaces and four new methods on Context\PluginScope, which only the host implements. Nothing is removed and nothing logs.

## 1.160

WORKSPACE HANDLES: a workspace's `slug` is now its public @handle, unique on the installation, and an owner may change it; the old one still leads to the workspace for 90 days. New event `tenant.handle_changed` (`id`, `old_handle`, `new_handle`, `by_profile_id`) so a plugin that stored a handle can update it (WHIT-1363, design section 36 §3, HD.4).

Purely additive: one new event.

## 1.159

STOCK IN THE BOOKS: extension point `Contribute\WorkspaceAccountingExport` (IV.22): core hands each posted stock batch, as an `Inventory\StockPosting` of `Inventory\StockPostingMove`s with their places, virtual roles, branches and values, to the one export bound in the container, inside the stock transaction, for each workspace whose `keepsStock()` answers true; throwing refuses the batch. Values come from core's moving average cost (IV.18). Core accounting is the default export and posts each batch to the stock journal (WHIT-1318 A4a, design section 31 §6.3, section 32 §6).

Purely additive: one new extension point and two value objects.

## 1.158

EXPENSE CLAIMS: `Accounting\Invoice` carries `claimantProfileId`, set on an expense claim (a supplier bill from the member of staff who paid, through their own contact). New event `accounting.expense.claimed`, with an `.async` twin, when a person files one (WHIT-1318 A3b, design section 32 §5.3, Q5).

Purely additive: one new optional constructor argument on Accounting\Invoice.

## 1.157

SUPPLIER BILLS AND PAYMENTS MADE: `Accounting\Invoices` drafts a supplier bill with `kind` `purchase` (a supplier, their own `supplierNumber`, input tax codes, cost or asset accounts) and `issue()` posts it (Dr costs and the tax to reclaim, Cr We owe suppliers); `credit()` makes a supplier credit. `Accounting\Payments::recordMade()` records money paid to a supplier, settling the bill named; a cheque dated later waits on Cheques we wrote. Writes on bills act as a person holding `bills:write`. New events `accounting.bill.posting` (a filter that can veto), `accounting.bill.posted` and `accounting.bill.paid`, each notification with an `.async` twin. Core accounting now implements `Contribute\WorkspaceCommissionExpenses`: a closed commission period posts Staff commission against Commission to pay (WHIT-1318 A3a, design section 32 §5.3, §5.4).

Purely additive: one new method on Accounting\Payments, which only the host implements.

## 1.156

PAYMENTS: host service `Accounting\Payments` records money a customer paid (`recordReceived()` with a `Accounting\PaymentRequest`: posted at once, settling an invoice when named, a provider's fee to Bank and payment fees), settles invoices with what a payment has left (`allocate()`), moves money between the workspace's own accounts (`recordTransfer()`, a payment provider's payout to the bank), and reads payments (`Accounting\Payment`). On the plugin context as `$ctx->accounting()->payments()`; its payments belong to the plugin and its external references are kept under its name, so Whity Pay's payment id records once. New events `accounting.payment.recorded`, `accounting.payment.allocated`, `accounting.invoice.paid`, `accounting.invoice.partly_paid` and `accounting.cheque.bounced`, each with an `.async` twin (WHIT-1318 A2b, design section 32 §5.4, §5.5).

Purely additive: one new method on Context\AccountingScope, which only the host implements.

## 1.155

SALES INVOICES AND TAXES: host services `Accounting\Invoices` (sales invoices and credit notes: draft, issue, credit, cancel a draft; read) and `Accounting\Taxes` (the workspace's tax codes, the code for an item's tax category, a line's net and tax), on the plugin context as `$ctx->accounting()->invoices()` and `->taxes()`. Drafts and credit notes made through the context belong to the plugin and its external references are kept under its name; the container's copy reads. Value objects `Accounting\Invoice`, `Accounting\InvoiceLine`, `Accounting\TaxCode`, `Accounting\EInvoiceResult`. Extension point `Contribute\WorkspaceEInvoicing`: one connector bound in the container reports issued invoices to a tax authority (JoFotara first). New events `accounting.invoice.issuing` (a filter that can veto), `accounting.invoice.issued` and `accounting.invoice.credited`, each notification with an `.async` twin (WHIT-1318 A2a, design section 32 §5.2, §7).

Purely additive: two new methods on Context\AccountingScope, which only the host implements.

## 1.154

ACCOUNTING: host services `Accounting\Accounts`, `Accounting\Ledger`, `Accounting\Periods` and `Accounting\Reports` read core's chart of accounts, its append-only double-entry ledger, its months and the trial balance without HTTP, and `Context\AccountingScope` puts them on the plugin context as `$ctx->accounting()`. An `Accounting\EntryRequest` posts balanced lines in the base currency's minor units, in an open month, under the plugin's own name, acting as a person holding `accounting:post`, idempotent by key, undone by `reverse()` (the mirror entry). Entries are hash-chained per workspace. A plugin adds accounts it owns through the context's `accounts()`; the container's copies only read (`use_plugin_context`). Refusals throw `Accounting\AccountingRejected` with a stable reason (`unbalanced`, `period_closed`...). New events `accounting.entry.posting` (a filter that can veto), `accounting.entry.posted`, `accounting.entry.reversed`, `accounting.period.closed` and `accounting.period.reopened`, each notification with an `.async` twin (WHIT-1318, design section 32).

Purely additive: one new method on Context\PluginScope, which only the host implements.

## 1.153

COMPANY STAMPS: `Hooks\Events::ROUTE_STAMPED` (`route.stamped`, with its `.async` twin) fires after a holder applied a company stamp on a route's stamp step, with ids only and the `stamp_id` (#1729).

Purely additive.

## 1.152

LOGS, ERRORS, ROUTE LIMITS AND INSTALL CALLBACKS (#1686, WHIT-1331)): `Context\PluginScope::log()` gives `Log\PluginLog` and `Context\PluginScope::errors()` gives `Log\ErrorReporter`; both pass everything through core's error scrubber and are tagged by the host with the plugin and workspace. A plugin route may declare `'rateLimit' => <calls a minute>` (1 to 10000), per person or, signed out, per address; past it the host answers 429. `PluginInstallLifecycleInterface` is told once per version per deployment that the plugin was installed or upgraded, after its migrations.

Purely additive: two new methods on PluginScope, which only the host implements; one optional route key; one optional interface.

## 1.151

DECLARED SERVICES AND WORKSPACE TABLES (#1693): `Contribute\PluginCapabilitiesInterface` lets a plugin say which `Context\PluginScope` services it uses (`Context\Service`) and which of its own tables it reaches; its context then gives only those, and anything else throws `Context\ServiceNotDeclared`. `Context\PluginScope::database()` gives `Database\WorkspaceTables`: select, count, insert, update, delete and transactions on the declared tables, the host adding `tenant_id` to every condition and row, so no call reaches another workspace; refusals throw `Database\TableRefused`. The operator sees each plugin's declaration in `GET /api/plugins` (WHIT-1330).

Purely additive: a plugin that declares nothing keeps every service as before; `database()` is new and needs the declaration. One new method on PluginScope, which only the host implements.

## 1.150

EMBEDDED SCREENS CALL THEIR OWN API (#1688): an `embed` screen's page talks to the app over a postMessage bridge, protocol `Frontend\FrameBridge::PROTOCOL`; `Frontend\FrameBridge::script()` is the page side (`whity.ready()`, `request()`, `resize()`, `navigate()`, `toast()`). The app makes the page's API calls with a five-minute token bound to the routes of the plugin that registered the screen, never with the person's cookies, and the route's permission is checked against the person as usual. A core route or another plugin's route refuses the token (WHIT-1329).

Purely additive: one new class; an embed page that does not use the bridge works as before.

## 1.148

COMMISSION TO THE BOOKS (WHIT-1334, design section 35 §4.3): when an owner closes a commission period, core freezes each member of staff's totals and hands the close (`Calendar\CommissionClose`, its `Calendar\CommissionCloseLine`s) to the one `Contribute\WorkspaceCommissionExpenses` bound in the container, which answers the reference it booked it under. New event `calendar.commission.closed`, with an `.async` twin.

Purely additive.

## 1.147

WALK-INS (WHIT-1334, design section 35 §3): a workspace template may set the calendar's `walkins_enabled`, which turns on the walk-in queue at the front desk, and give a role `calendar:front_desk`. Older hosts refuse a template that sets it, so a template plugin that does needs `^1.147`.

Purely additive.

## 1.141

NOTICES BY EMAIL: a type in `Notification\PluginNotificationsInterface::getNotificationTypes()` may carry `emailDefault` (bool, optional, false when left out). Every notice still lands in the inbox; with `emailDefault` it also goes by email to a person who never chose for the type. The person's own choice always wins, and the workspace's email switch applies as for core notices. The email carries the Notice's subject and body only, never `data` (WHIT-1250, #2209).

Purely additive: one optional key. Older hosts ignore it and keep notices in-app, so a plugin that needs the email needs `^1.141`.

## 1.137

LOTS, SERIAL NUMBERS AND EXPIRY: `Inventory\Lots` reads an item's batches and serial numbers (`Inventory\Lot`) and what is expiring, through `$ctx->inventory()->lots()` or the container. An item keeps batches when its `tracking` is `lot` (each batch with its expiry) or `serial`. A `Inventory\MoveLine` gains `lotId`, `lotCode`, `expiresOn` and `madeOn`: stock coming in names its batch (a new code makes it), stock leaving may name one or takes the batches that expire first. `Inventory\Move` gains `lotId`. New events, fired once per batch by a daily job: `stock.lot.expiring` and `stock.lot.expired`, each with an `.async` twin (WHIT-1235, design 31 §3.5).

Purely additive: one new method on Context\InventoryScope, which only the host implements, and new optional constructor arguments, last, on MoveLine and Move.

## 1.133

USAGE METERS, READ-ONLY (section 33 §5, BM.17): the host service `Usage\Usage` gives a plugin its workspace's usage meters for a month, as Billing > Usage shows them: seats, customers, items, invoices, storage, messages by channel, agent runs and tool calls, and API calls, each with what was used, its base and whether it is near or past it (`Usage\UsageMeter`). Past a base is a warning only; nothing is ever refused.

Purely additive: one new host service, null on older hosts.

## 1.132

QUOTES: `Contribute\WorkspaceQuoteConversion` turns an accepted quote into something else, read as a `Sales\QuoteSnapshot` with its `Sales\QuoteSnapshotLine`s; it answers a `Sales\ConversionCheck` and a `Sales\ConversionResult`. Core's inventory (sales orders) and accounting (invoices) are its first implementations. New events: the filter `sales.quote.sending` (can veto) and `sales.quote.created|sent|accepted|declined|expired|converted|cancelled`, each with an `.async` twin (WHIT-1321, design section 34 §3).

Purely additive.

## 1.131

A WORKSPACE TEMPLATE NAMES ITS THEME (WHIT-1225, 30-themes §14.6, TH.23): `Manifest\WorkspaceTemplateValidator` accepts an optional `theme`, a theme id such as `templates.market`, usually one the same plugin ships through `Contribute\PluginThemesInterface`. Choosing the template offers that theme, on by default; core sets it only while the workspace still has the installation's theme, and skips it when no theme by that id is installed.

Purely additive: one new optional manifest key. Older hosts refuse a manifest that carries it, so a plugin that sets `theme` needs `^1.131`.

## 1.130

CORE PERMISSIONS FOR A PLUGIN'S ROLES, with the operator's approval (#2256): `Contribute\CorePermissionRequestsInterface` lets a plugin say which core permissions its roles need (`['hr' => ['calendar:write', 'calendar:manage']]`). Nothing is granted until an operator approves it, per role and per workspace; an approval grants exactly what was asked, is recorded with the operator, can be revoked, and goes when the plugin is turned off. The host service `Contribute\CorePermissionGrants` answers whether a grant is in place. Also: a member of staff now puts time off on their own calendar through `Calendar\TimeOff` with no `calendar:write`.

Purely additive: one new optional interface and one new host service.

## 1.129

PURCHASE ORDERS: `Inventory\Orders` drafts a purchase order for a supplier contact, sends it (to the workspace's purchase route when one is chosen, else approved at once) and receives it in parts, each receipt an `Inventory\Operation` posting `supplier → place` at the order's cost; more than ordered past the workspace's tolerance is refused unless allowed. `Inventory\Order` and `Inventory\OrderLine` carry it. A plugin writes through `$ctx->inventory()->orders()`, bound to the loaded plugin; the container's copy only reads. New events: the filter `inventory.order.submitting` (can veto) and `inventory.order.created|approved|rejected|partly_done|done|cancelled`, each with an `.async` twin (WHIT-1234, design section 31 §3.7).

Purely additive: one new method on Context\InventoryScope, which only the host implements.

## 1.128

STOCK OPERATIONS: `Inventory\Operations` adjusts stock with a reason from the workspace's list, counts it (expected taken as each line is counted, blind counts optional) and moves it between places (sent, on the way, received), each as an `Inventory\Operation` with its `Inventory\OperationLine`s. An adjustment or a count's differences worth more than the workspace's value waits for approval on its route before it posts. A plugin writes through `$ctx->inventory()->operations()`, bound to the loaded plugin like `stock()`; the container's copy only reads. New events `inventory.operation.done`, `inventory.count.differences`, `stock.level.below_reorder` and `stock.level.restored`, each with an `.async` twin (WHIT-1233, design section 31 §3.6, §3.9).

Purely additive: one new method on Context\InventoryScope, which only the host implements.

## 1.127

INVENTORY: host services `Inventory\Items`, `Inventory\Locations`, `Inventory\Stock` and `Inventory\Units` read and change core's items, places and stock without HTTP, and `Context\InventoryScope` puts them on the plugin context as `$ctx->inventory()`. Stock is an append-only ledger of moves from one place to another; a plugin writes it only through the context, whose `stock()` is bound to the loaded plugin, so its moves are stored under its own name, act as a person holding `stock:adjust`, can be made idempotent, and are undone by reversing moves. `Inventory\Quantity` keeps quantities exact (whole steps of a unit, never floats). New events `stock.moving` (a filter that can veto), `stock.moved` and `inventory.item.created|updated|archived` (WHIT-1232, design section 31).

Purely additive.

## 1.125

THEMES: a plugin ships theme files with `Contribute\PluginThemesInterface`; the host checks each against the theme format (`schemas/theme/v1.json`) and lists them in the workspace's theme picker, where a person chooses one; a plugin never applies a theme. `Context\PluginScope::themes()` gives `Theme\WorkspaceTheme`, the workspace's compiled theme and the themes it can choose, read-only, with the workspace from the context (D2). `PluginThemeInterface` is @deprecated, working through 2.0.x (WHIT-1225, decisions TH.1-TH.14).

Purely additive: one new method on PluginScope, which only the host implements.

## 1.124

RELEASE 0.2.31, THE FIRST ONE-MINOR-PER-RELEASE ENTRY (decision D7): `PluginContext` is the one entry point (D3): `\Whity\app(PluginContext::class)->for($this)` gives a `Context\PluginScope` with settings, secrets (`Secrets\WorkspaceSecrets`, the workspace from the context, D2), files, documents, notify, jobs, audit and http; a service the host lacks throws `Context\ServiceUnavailable`. The seven `->for($this)` factories and `PluginHomeCardInterface` (D5) are @deprecated, working through 2.0.x. `submission.reviewed` fires again, from the route step where the office records its answers, with `route_id`, `step_id` and `decided` added (WHIT-1243). Other lanes' SDK additions in 0.2.31 join this entry.

Purely additive: deprecations only; every existing name keeps working.

## 1.123

ONE ERROR TYPE: every exception the SDK defines implements `SdkException`, so a plugin can catch "the host refused this" in one place. Each still extends \RuntimeException as before. The hook catalogue in docs/wiki/HOOK_SYSTEM.md lists every published event with its kind, and the reference page docs/wiki/Plugin-SDK-Reference.md names every SDK interface (WHIT-1230).

Purely additive: no class changes its parent and no signature changes.

## 1.122

OUTBOUND HEADERS AND ADDRESSES: `Http\Outbound\HttpResponse::$headers` and `header()` carry the answer's headers (`Retry-After`, `Location`), and `Testing\RecordedHttpClient::on()` scripts them. `Http\Outbound\AddressPolicy::publicOnly()` is an opt-in for `Http\Outbound\StreamHttpClient` when a person supplies the URL: the host is resolved once, refused when any address is not public, and the connection goes to the checked address (#2151).

Purely additive: the new constructor arguments are optional and nothing changes without a policy.

## 1.121

SEVERAL REFERENCES: a `referenceSelect` block takes `multiple: true` to pick several rows from its `source`. Its value is then a list of `valueField` strings shown as chips, and `required` means at least one (#1437).

Purely additive: without `multiple` a reference select submits one string, as before.

## 1.120

TIME OFF AND AWAY: `Calendar\TimeOff` is the host service that puts real time off on a person's calendar (create, cancel, forPerson, byExternalRef), as the acting person with the time-off route's checks, idempotent by the plugin's own reference; refusals throw `Calendar\TimeOffRejected`. `Delegation\Away::at()` reads whether a person is away at a moment (their "I'm away" period or time off) and who stands in for them; "I'm away" gains the `plugins` cover for a plugin's own approvals (WHIT-1210, issue #2132).

Purely additive.

## 1.119

CONTACTS: the host service `Contacts\Contacts` lists, reads, finds by a custom field, creates and updates core's customers and suppliers without HTTP, writes acting as a person who holds `contacts:write`, and `PluginContactFieldsInterface` declares a plugin's own fields on contacts (`northwind.supplier_code`), checked by `Manifest\ContactFieldValidator`, made in each workspace where the plugin is on and archived with their values kept where it is off (WHIT-1209, #2131).

Purely additive.

## 1.118

TRIAL CHECKOUT: `Billing\TrialCheckout` is the optional portal interface for a checkout that takes the card now and charges when a free trial ends. The host uses it when a workspace already in a trial of a plan adds a card, so the trial is never cut short (WHIT-1207).

Purely additive.

## 1.117

DISPLAY NAMES: `PluginDisplayNameInterface` gives a plugin the name people read, in English and Arabic ("Whity for Salons", "Whity للصالونات"), shown on Settings › Plugins and in a workspace template's offer instead of its id. `getName()` stays the id. Without it, people see the id (WHIT-1198).

Purely additive.

## 1.116

WORKSPACE TEMPLATES: `PluginWorkspaceTemplatesInterface` lets a plugin offer ready starts for one kind of business, shown right after a workspace is created. A template is a versioned manifest, data only: workspace defaults, booking rules and hours, services with prices per currency, roles, forms, documents, example contacts and bookings (removed in one click), the steps of its guided setup, and the paid plugin it offers with a trial. Core applies it as the person choosing it, adding only what is missing, and grants a role only permissions that person holds. `Manifest\WorkspaceTemplateValidator` checks the shape (WHIT-1194).

Purely additive.

## 1.115

THE DASHBOARD: `PluginDashboardInterface` lets a plugin add setup points to the dashboard's "Finish setting up" card, each opening one of its guided-setup steps or screens and marked done by its own status route, and widgets of four kinds (stat, list, chart, actions) built from blocks, each with a permission, the sizes it fits and one data route. Core lists them only to people holding the permission in a workspace where the plugin is on, and people hide, show, move and resize widgets on their own dashboard. `Manifest\DashboardValidator` checks the shape (WHIT-1177).

Purely additive.

## 1.114

OUTBOUND HTTP: `Http\Outbound\HttpClient` is the one way plugin code calls another server, and `Http\Outbound\StreamHttpClient` implements it over PHP streams: https only unless asked (`allowHttp`), verified TLS, no redirects, timeouts, a size cap, and failures that name the host and nothing else. `Testing\RecordedHttpClient` answers from a script for tests. From Whity Pay's own client (WHIT-1058).

Purely additive.

## 1.113

SETUP INPUTS: block forms gain `timeInput` (HH:MM), `weeklyHours` (a week of opening or working hours, open/closed per day, breaks, copy to every day, submitted as the calendar's `{weekday, start_time, end_time}` rows) and `checkboxGroup` (several choices, submitted as a list). `colorInput` takes `swatches`, and `fieldArray` takes `default` rows and an `addLabel`, so a setup screen offers a ready list to tick and edit instead of text to type (WHIT-1172).

Purely additive.

## 1.112

WORKSPACE OWNERS: `Hooks\Events::WORKSPACE_OWNER_ADDED`, `Hooks\Events::WORKSPACE_OWNER_REMOVED` and `Hooks\Events::WORKSPACE_OWNERSHIP_TRANSFERRED`, when a workspace changes hands or gains or loses a co-owner (WHIT-1170).

Purely additive.

## 1.111

QR CODES: `Print\QrCode` encodes bytes as a QR code and draws it as SVG or a data URI, so a plugin prints a code without a vendor package. It moved here from Front Office's receipt (WHIT-1060).

Purely additive.

## 1.110

SOLD PER SEAT: a paid plugin's `PluginAccessInterface::getAccess()` may add `seats`, one of its own integer settings counting what the workspace has (Whity for Salons: chairs). The host buys that many, and changes the subscription's quantity when the count changes. `Billing\QuantityCheckout` is the optional portal interface for a checkout of several of one price (WHIT-1152). `Setup\WorkspaceSetup` also reaches bookings (list, create, check in) and contacts (list, create), for a salon's walk-ins and commission (WHIT-1154).

Purely additive.

## 1.109

GUIDED SETUP: `PluginOnboardingInterface` lets a plugin declare a step-by-step setup, each step a block screen with a status route saying which steps are done; core draws it as a stepper and opens it right after the plugin is turned on. `Setup\WorkspaceSetup` also reaches the workspace's people and staff invitations. A plugin's declared dependencies are turned on with it in a workspace (WHIT-1148).

Purely additive.

## 1.108

WORKSPACE SETUP FOR PACKS: `Setup\WorkspaceSetup` lets a plugin set a workspace up through core's own routes (calendar settings, services, staff and hours; workspace settings; forms), as the person acting there and with only that person's permissions, so an industry pack can prepare a workspace when it is turned on (WHIT-1129).

Purely additive.

## 1.107

PAID PLUGINS, SWITCHED ON PER WORKSPACE: `PluginAccessInterface` lets a plugin say what a workspace needs to use it: an entitlement its plan or add-on grants, the product it is sold as (`plugin.<slug>`) and an optional trial. When access ends it has 7 days of grace, then turns read-only. `PluginWorkspaceLifecycleInterface` tells a plugin a workspace turned it on or off, so it can set the workspace up. `Billing\WorkspaceAddons` is the host service a billing plugin calls to grant and revoke a workspace's add-on plans (WHIT-1125).

Purely additive.

## 1.106

ONE WHITY ID TOKEN VERIFIER: `Auth\Jwt\IssuerTokenVerifier` verifies a JWT from one issuer (Whity ID): issuer, `typ`, signature against the issuer's discovered key set, `exp`, `nbf`, `iat` and `aud`. `Auth\Jwt\JwsVerifier` checks a signature against a key set (RS256/384/512, ES256/384/512 only), `Auth\Jwt\JwksCache` caches key sets with a refetch for a rotated key, and `Auth\Jwt\HttpsJson` is a small https GET for metadata. Needs only PHP's openssl extension. The host, the store plugin and the builder connector share it (WHIT-1026).

Purely additive.

## 1.105

CUSTOMERS INVITE THEIR TEAM: `Hooks\Events::MEMBERSHIP_CUSTOMER_INVITING` runs before a customer's team invitation is written; a listener may refuse it with `Hooks\HookVetoException` or attach `annotations`. `Hooks\Events::MEMBERSHIP_CUSTOMER_JOINED` also fires when such an invitation is accepted, with `via` `invitation`, `invitation_id`, `invited_by` and the `annotations` (#1872, WHIT-996).

Purely additive.

## 1.104

CUSTOMER-GRADE PLUGIN PERMISSIONS: a plugin implements `PluginCustomerPermissionsInterface` to list those of its own permissions that reach only the caller's own records. A workspace's customers may then hold them, and Settings > Sign-up may offer a role made of them, whatever their action (`manage`, `upload`, `review`). The host refuses core and administrative resources, permissions the plugin does not own, and resources another plugin also declares, and forgets the list when the plugin is disabled (#1872, WHIT-995).

Purely additive.

## 1.103

DOCUMENT BLOCKS: a plugin adds blocks to the document editor (editor M7, E.17–E.20). A code plugin implements `PluginDocumentBlocksInterface` with `Documents\DocumentBlock` declarations; a workspace plugin lists the same shape under `documents.blocks` in its manifest (`Manifest\DocumentBlockValidator`). A block is a declaration, never code: its fields, a view and an optional print view in the screen vocabulary's display blocks, naming fields as `{{data.key}}`. Whity's own renderer draws it, and a Verified plugin's blocks carry the mark. Without a print view a block is for notes and wiki pages only (WHIT-993).

Purely additive.

## 1.102

WHITY'S OWN BILLING EMAILS: the host service `Mail\BillingEmails` sends a `Mail\WorkspaceEmail` in the INSTANCE's brand to a workspace's members who hold `billing:pay`, in the workspace's language (EM.1 `payment-failed`, `whity-receipt`). Only a plugin that declares `PluginBillingEmailsInterface` and that the operator granted (`plugins.billing_email_senders`, empty by default) may send, a few a day per workspace at most (WHIT-985).

Purely additive.

## 1.101

LOCALIZED TEXT IN BLOCK SCREENS: any text a person reads in a `screen: 'blocks'` descriptor (its label, and label, title, placeholder, emptyText, description, confirm, trigger and itemLabel anywhere in the tree, `value` on `text`, `text` on `heading`, `body` on `alert`) may be an `I18n\LocalizedText` value `{en, ar}`. The host serves it in the reader's language; renderers still receive strings. `Frontend\Blocks\BlockText` lists the fields and resolves a tree, and `Frontend\Blocks\BlockValidator` accepts the objects (WHIT-984).

Purely additive.

## 1.100

EMAIL AS THE WORKSPACE: the host service `Mail\WorkspaceEmails` sends a `Mail\WorkspaceEmail` as a workspace, in its brand and language and the EM.1 layout: heading, paragraphs, label-value rows, one button, a note and the footer notice, plain text only. Best effort: false, never an exception. For what a business sends its customers, such as Front Office's invoices and receipts (WHIT-978).

Purely additive.

## 1.99

CUSTOMER MESSAGES: the host service `Messaging\CustomerMessages` lets a plugin tell one of the workspace's customers something through Messages, trying channels in the plugin's order (`whatsapp` matches an installed WhatsApp channel, then `email`), in the customer's own conversation and marked as sent by the plugin (WHIT-967).

Purely additive.

## 1.98

CALENDAR AND BOOKINGS, ADR 0017: `PluginBookingPaymentInterface` gives the host a `Calendar\BookingPaymentStep` that can require a payment, such as a deposit, before a booking is confirmed; core holds the slot as `pending_payment` and the plugin settles it through the host service `Calendar\Bookings`. `PluginCalendarBusyInterface` adds busy times from outside core, read when free times are listed and again inside the person's lock, failing open. `Calendar\CalendarEvents` keeps outside events on a person's calendar. `Hooks\Events::BOOKING_CREATED` and the other calendar and booking events carry ids only (WHIT-943).

Purely additive.

## 1.97

MESSAGES AND INBOX SOURCES, ADR 0016: `Messaging\MessageChannel` and `PluginMessageChannelsInterface` let a plugin add a channel such as WhatsApp or SMS: send, receive (the channel verifies the provider), delivery status, capabilities and templates. The host namespaces it `<plugin>:<key>`, meters it and isolates its failures. `Inbox\InboxSource`, `Inbox\KeysetInboxSource` and `PluginInboxSourcesInterface` let a plugin's items reach the merged inbox, ordered by `Inbox\InboxOrder` (urgent first, then newest) and paged by `Inbox\InboxCursor`. `Inbox\InboxItem` moved here from core and gained `urgent` (#881, WHIT-937).

Purely additive.

## 1.94

ROUTE AND FORM EVENTS: `Hooks\Events::DOCUMENT_ROUTED` and `Hooks\Events::DOCUMENT_ROUTE_ACTED` are published constants for what core already fired. New: `route.sent_back`, `route.resubmitted`, `route.completed`, `route.signed`, `document.finalised`, `form.submitted`, `submission.reviewed` and `submission.withdrawn`, each after the change is saved and carrying ids only. A form submission's final document fires `document.issuing` and `document.issued` with `origin: route` (WHIT-923).

Purely additive.

## 1.93

TRANSLATABLE FIELDS: `I18n\LocalizedText` holds the `x-whity-localized-text` OpenAPI marker and the `{ar?, en?}` value contract the schema-driven screens read, with helpers to check a value and pick the text for a language (#521).

Purely additive.

## 1.92

PLUGIN AUDIT: the host service `Audit\PluginAudit` records an entry with a target and reads the plugin's own entries in the current workspace. The host attributes every entry: names go under the plugin's namespace, and the actor, IP address and workspace come from the request or job (WHIT-1032).

Purely additive.

## 1.91

PLUGIN JOBS: the host service `Jobs\PluginJobQueue` enqueues a plugin's own declared jobs in the current workspace and reads their status, and the optional `Jobs\PluginScheduledJobsInterface` declares cron schedules run once per workspace. A plugin can neither enqueue nor see another plugin's jobs (WHIT-1031).

Purely additive.

## 1.90

NOTIFIER: the optional `Notification\PluginNotificationsInterface` declares notification types with English and Arabic labels, and the host service `Notification\PluginNotifier` sends them to a person, role or unit in the current workspace, in each recipient's language. Only active members are reached, opt-outs apply, and types are namespaced under the plugin, so none can pose as a security or billing notice (WHIT-1030).

Purely additive.

## 1.89

OBSERVE-ONLY LISTENERS AND THE REST OF THE EVENT CATALOGUE: a `getHooks()` subscription with `'observe' => true` sees the event, but its return value is ignored and it cannot change the payload or veto. `Hooks\Events` publishes the membership, registration, federated sign-in, resource grant, period close report, data type lifecycle and boot-time events core already fired (WHIT-1033).

Purely additive.

## 1.88

PLUGIN SETTINGS AND SECRET FIELDS: the host service `Settings\PluginSettings` reads and writes a plugin's own declared keys for the current workspace, `Hooks\Events::PLUGIN_SETTINGS_CHANGED` says one changed, by key, and `Secrets\PluginSecretFieldsInterface` with a `secretField` block lets a person enter a secret the host stores and never sends back (WHIT-1016).

Purely additive.

## 1.87

REQUEST CONTEXT: `Http\Request` gains `getWorkspaceId()`, `getLanguage()`, `getActorKind()` (person, agent, system; null when nobody is signed in) and `isAgent()`. The host stamps them on every route, MCP tool and resource call, from its own authorization, never from what the caller sent (WHIT-1015).

Purely additive.

## 1.86

STORE LICENCE SALES: a billing plugin sells paid store plugin licences through `PluginLicenceSalesInterface`, and the store reaches it as `Billing\LicenceSales`: checkout() for an installation, status() for the truth. The host keeps ONE seller, stamped with its plugin name (`Billing\ProvidedBy`) and refuses a second, so no other plugin can answer in its place. `Billing\LicenceSaleStatus::$testMode` marks a licence bought in the provider's test mode, which is never active. And `Billing\AccessRefresh`: any plugin may ask the host to re-read one workspace's access through the active portal; only the subject goes in, never a state, throttled and audited (WHIT-1013).

Purely additive.

## 1.85

STORE LICENCES: the host service `Licensing\StoreLicence` answers whether a paid plugin from the Whity store is licensed on this installation, as a `Licensing\LicenceState`: `licensed`, `grace` with an until date, or `unlicensed`. The host fetches the store's signed statement over the installation's Whity ID connection, verifies it against the store's pinned key, caches it, and keeps answering through a 7-day offline window. A plugin never sees a token or a key (store licensing, PR-4).

Purely additive.

## 1.84

SERVICE ROUTES: a plugin route declared `'service' => '<scope>'` is called server to server with a client-credentials JWT from the deployment's trusted issuer (Whity ID), for an operator-allowed client, this deployment's audience, at most ten minutes long and carrying the scope. The handler reads the verified caller with `Http\ServiceCall::from()`. Only the issuer's own client may act for a person (`sub_on_behalf`); `Identity\LinkedPeople` resolves that person through that issuer, only for workspaces where they hold the asked permission. And `Billing\PlanCatalogue`: read-only plan prices, so a billing plugin prices a plan as the host does without reading its tables (WHIT-1011).

Purely additive.

## 1.83

BULK ISSUING: `Documents\Documents::issueMany()` takes a `Documents\BulkIssueRequest` (one template, up to 500 `Documents\BulkIssueItem`s, a batch key) and issues it in the background; `Documents\Documents::batch()` reads its `Documents\BulkIssueStatus` with a `Documents\BulkIssueItemResult` per item. The batch key makes a resend return the same batch; each item gets an origin key, so a resumed batch never issues twice. Each item is checked and preflighted as the submitter when it runs. New reasons `batch_key_conflict` and `forbidden` (WHIT-997). Documents is implemented by the host only, so the new methods are additive for plugins.

## 1.82

TEMPLATE READER: `Documents\Templates`, resolved as a host service, lists and reads the workspace's published templates (`Documents\TemplateInfo`) with the merge fields their published version prints (`Documents\TemplateField`: path, label, source template, record or host, required, sample). It answers for the caller Documents acts for: the person in a request, or a background plugin's own bound templates where allowed (WHIT-996).

Purely additive.

## 1.81

STARTER TEMPLATES: a workspace plugin ships templates under `documents.starters` in plugin.json (`Manifest\DocumentStarterValidator`, `PluginManifest::documentStarters()`). The host seeds each into a workspace when the plugin goes live there, published, and binds it to its slot when the slot has no template. Seeded once; a copy the workspace changed is never overwritten; an untouched copy follows the plugin's updates (WHIT-995).

Purely additive.

## 1.80

AGENT CONTEXT: the optional `PluginMcpResourcesInterface` offers MCP resources, `whity-plugin://<slug>/<path>`, read per call with the caller's `Mcp\McpToolContext`. A plugin's resources and its prompts (`PluginMcpInterface`, now served with their `messages` and `arguments`) reach agents only from a Verified plugin the operator grants agent context, install-wide and audited, and each must declare `requiredPermission`, checked per caller (WHIT-993).

Narrows 1.9: an ungranted plugin's prompts, and any plugin prompt without a `requiredPermission`, are no longer served.

## 1.79

AI CONNECTIONS: the host service `Mcp\McpConnections` lists the workspace's active MCP connections, as the person whose request it is (the whole workspace with `mcp:tokens:manage`, otherwise their own), never with a token, jti or hash. Events `Hooks\Events::MCP_CONNECTION_CREATED`, `MCP_CONNECTION_GRANT_CHANGED` and `MCP_CONNECTION_REVOKED`, by connection id, after the change (WHIT-992).

Purely additive.

## 1.78

PROPOSAL EVENTS AND PREVIEWS: `Hooks\Events::AGENT_PROPOSAL_CREATED`, `AGENT_PROPOSAL_DECIDED` (approved, declined or expired) and `AGENT_ACTION_UNDONE`, ids and the tool's name only, after the change, listeners unable to refuse or change it. An authored tool's optional `preview` (`PluginMcpToolsInterface`) shows the person deciding an agent's proposal what it would change, as label, before and after rows; the host runs it in a transaction it always rolls back, refuses mail, notifications, jobs and events while it runs, and gives it two seconds. Only the person who granted the agent decides a proposal (WHIT-991).

Purely additive.

## 1.77

A PLUGIN CAN BE THE DEPLOYMENT'S BILLING PORTAL: `PluginBillingPortalInterface` returns a `Billing\BillingPortal`, and the host routes its existing billing surface through it when no hosted billing service is configured: checkout, the return page, plan and quantity changes, receipts, the provider's customer portal, operator refunds, and provider notifications at `POST /api/billing/provider-webhook`. The plugin translates to one payment provider; the host still owns the subscription record, the plan and the entitlements, and reads them back from accessFor() rather than from a notification's payload (WHIT-1010).

Purely additive.

## 1.76

DOCUMENT RENDERING IN JOBS: `Render\DocumentRenderer` resolves in queue jobs and CLI commands too, not only in requests (#1151). Each process builds one per-tenant storage stack, so a job's document is stored where the same tenant's request would store it. No signature changes.

## 1.75

AGENTS FOR PLUGINS: the host service `Agents\Agents` lists the workspace's AI agents and reads their activity, as the person whose request it is: everything for somebody with `agents:manage`, otherwise only the agents they use and their own activity, and nothing with no person. Never a call's arguments. Lifecycle events `Hooks\Events::AGENT_CREATED`, `AGENT_UPDATED`, `AGENT_ARCHIVED`, `AGENT_RESTORED`, `AGENT_PAUSED` and `AGENT_RESUMED`, ids only, after the change (WHIT-990).

Purely additive.

## 1.74

NARROWING SCOPE FOR PLUGIN RESOURCE TYPES: `Rbac\ResourceScope` answers which records of a plugin's resource type a caller may act on, as a `Rbac\ResourceReach`. Record-level permission checks only ever widen, so a plugin that filtered a list with `hasPermission()` and a resource let every row through; the reach is the second check ANDed with the permission. It is always a subset of what `hasPermission()` allows, and unrestricted only when the caller holds the permission and a plugin-named "every record" permission tenant-wide (#1074).

Purely additive.

## 1.73

CUSTOMER SIGN-UP: `Hooks\Events::MEMBERSHIP_CUSTOMER_JOINED`, `membership.customer_joined`, fires when somebody joins a workspace as a customer through its own sign-up, at once when sign-up is Open or on an admin's approval. Ids only, after commit, and the return value is ignored (WHIT-915).

Purely additive.

## 1.72

PLUGIN ROLE GRANTS STAY THE PLUGIN'S OWN: `PluginRolesInterface` grants only permissions the plugin declares in `PluginInterface::getPermissions()`, never a core permission or one under a core resource, and only to a role the plugin created or one the operator approved for it. Uninstall removes only the grants the plugin made. A plugin that listed a core permission, or named a role it did not create, no longer gets that grant; the host logs it.

## 1.71

THE HOST DECIDES WHAT A TOOL WRITES: whether an AI agent may run a tool at once or must ask a person first starts from whether the tool only reads, and the host now decides that itself. A plugin route's tool reads only when its method is GET or HEAD; a `readOnlyHint: true` in its `mcp_annotations` on any other method is published as `false`. A hand-authored tool (`PluginMcpToolsInterface`) is a write for agents whatever its `annotations` say, so a person approves each agent call unless the tool declares an `undo` and the grant allows it. Expose a read an agent should run unasked as a GET route. Annotations stay hints for clients (WHIT-912).

No signature changes.

## 1.70

`user.creating` IS READ-ONLY: the payload is `email` and `role_id`, and the host ignores what a listener returns, so neither the email nor the role of the new user can be changed there. The password is no longer in the payload. A listener that must refuse a create throws `Hooks\HookVetoException`; the host writes nothing and answers `409 Conflict` with its `reason()` (WHIT-911).

Narrows the payload; a listener that read `password` or returned a changed `role_id` or `email` must stop relying on it.

## 1.69

PUBLIC READS: a route declared `'public' => 'read'` on GET `/api/<slug>/public/<name>/{key}` answers anybody holding the link. The host resolves the tenant from the same kind of key a public form uses, runs its limits and Origin check before the handler, which reads the result from `Http\PublicRead`, and serves it only when the operator has switched public reads on. On an older host the route is not public (WHIT-704).

Purely additive.

## 1.68

DOCUMENT REVISIONS: `Hooks\Events::DOCUMENT_REVISED` says a revision replaced a document (WHIT-888).

Purely additive.

## 1.67

PUBLIC FORMS: a route declared `'public' => 'form'` on POST `/api/<slug>/forms/<name>/{key}` takes anonymous browser submissions. The host resolves the tenant from the key and runs the limits, Origin check and bot check before the handler, which reads the result from `Http\PublicForm`. On an older host the route is not public (WHIT-906).

Purely additive.

## 1.66

DOCUMENT PREFLIGHT: `Documents\Documents::preflight()` and `Documents\PluginDocumentStore::preflight()` say whether a document would issue and every reason it wouldn't, writing nothing and allocating no number, in a `Documents\PreflightResult`. `document.issuing` listeners get `check_only` and can answer with `checks` (WHIT-892). Only the host implements these interfaces.

## 1.65

DOCUMENT NUMBERS: `Documents\DocumentNumberingRule` says when a document is numbered and what the number looks like. `Documents\TemplateSlot` and a manifest slot's `numbering` declare one, `Documents\IssueResult` returns the number, and `Hooks\Events::DOCUMENT_NUMBERED` says one was handed out at final approval (WHIT-684).

Purely additive.

## 1.64

PLUGIN AGENTS: the optional `PluginAgentsInterface` lets a plugin declare or customize agents under its own toolset root: a persona in English and Arabic, toolsets, where a person's grant starts, and the host feature flags it turns on (`Manifest\AgentFeatures`). Checked by `Manifest\AgentDeclarationValidator`, which refuses another plugin's or core's agent, a write at Allowed, and an unknown feature. Re-declaring a key with a higher version customizes it.

Purely additive.

## 1.63

PLUGIN FILES AND DOCUMENT TRACKING: the host services `Storage\PluginFiles` and `Documents\PluginDocuments` give a plugin its own files, kept per plugin and per workspace in the platform's storage layer, and its own documents, issued through `Documents` and recorded as the plugin's, with a QR verification code and the scan tracking for those documents only. `Storage\PluginFileController` is a generic upload and download endpoint a plugin wires into its own routes. `Storage\PluginFileStore::list()` is new and the storage driver gains a `list()` (WHIT-886).

Purely additive.

## 1.62

HOME CARDS: the optional `PluginHomeCardInterface` and `homeCard` in `plugin.json` add one card to the home page. It reads a GET route the plugin registered under the same permission, or counts a record type in a workspace plugin; `Manifest\HomeCardValidator` checks it and `Manifest\PluginManifest::homeCard()` reads it (WHIT-872).

Purely additive.) ->

## 1.61

AGENT PRESETS: the optional `PluginAgentPresetsInterface` and `agentPresets` in `plugin.json` ship ready-made agent templates: a persona in English and Arabic, toolsets and where a person's grant starts. Checked by `Manifest\AgentPresetValidator`, which refuses a preset that starts a write at Allowed; `Manifest\PluginManifest::agentPresets()` reads them (WHIT-818).

Purely additive.) ->

## 1.60

PLUGIN SECRETS: the host service `Secrets\PluginSecrets` gives a plugin its own `Secrets\SecretStore` (`for($this)`): `set`, `get` and `delete` a secret per workspace, encrypted with the host's key, kept apart by plugin, never read back by settings or the API, audited by key only. Resolvable in routes, MCP tools and jobs (WHIT-838).

Purely additive.) ->

## 1.59

WHO IS CALLING: `Mcp\McpToolContext` gains `actorKind` (person, agent or system), `principalKind`, and for an AI agent a stable `agentId` and a display `agentName`, plus the person's Whity ID `subject` when the call came in with a Whity ID token, so a tool can record "agent X for person Y" (WHIT-837).

Purely additive.) ->

## 1.58

BACKGROUND ISSUING: a job of a plugin that declares `issuesInBackground()` may issue through `Documents\Documents` with no person, where the workspace allowed it, only from its own slots and with only the permissions it declares. Otherwise it is refused with the new `Documents\DocumentNotIssuedException::BACKGROUND_NOT_ALLOWED` (WHIT-742).

Purely additive.) ->

## 1.57

ISSUE A DOCUMENT FROM AN AUTOMATION: the `issue_document` step joins the automation catalogue. It names one of the manifest's own `documents.slots` for the triggering record type, with optional merge values for the template's own fields as expressions over the record. The host issues through the workspace's binding for that slot, as the person the run acts for, under an origin key so a retry never issues twice (`Manifest\AutomationValidator`, WHIT-795).

Purely additive.) ->

## 1.56

DOCUMENTS FOR CODE PLUGINS: the optional `PluginDocumentsInterface` declares template slots (`Documents\TemplateSlot`) and the plugin's record types as merge fields (`Documents\DocumentFieldProvider`, `<plugin name>.<type>`), and says whether it would issue in the background. The host service `Documents\Documents` issues from a slot or a template for a record, as the person whose request it is, and refuses with `Documents\DocumentNotIssuedException` and a stable reason (WHIT-742).

Purely additive.) ->

## 1.55

TEMPLATE SLOTS: `plugin.json` gains `documents.slots`, the named places a workspace plugin needs a document template. Each has a label, a record type of the manifest's own and the document kinds that can fill it. The host addresses it as `<plugin>.<slot>`, a workspace binds one of its published templates to it, and issuing names the slot. Checked by `Manifest\DocumentSlotValidator`; `Manifest\PluginManifest::documentSlots()` reads them (WHIT-742).

Purely additive.) ->

## 1.54

MANIFEST TESTS: `plugin.json` gains `tests`, examples a record type's rules must keep: create a record, or from a given one update fields or make a move, acting with the roles `as` names, and expect it refused (on which fields) or the fields and state it leaves. Values are literals. Checked by `Manifest\ManifestTestValidator`; `Manifest\PluginManifest::tests()` reads them; the host runs them before a version can be published (WHIT-764).

Purely additive.) ->

## 1.53

AUTOMATIONS: `plugin.json` gains `automations`, what a workspace plugin does by itself when its records change. A trigger names a record type and an event (created, changed, a field changed, moved, moved into a state); an optional `when` expression; and steps from a closed catalogue (set fields, create a record, move, notify a role or a person field). Checked by `Manifest\AutomationValidator`, which refuses the designed steps this host doesn't run yet by name; `Manifest\PluginManifest::automations()` reads them (WHIT-763).

Purely additive.) ->

## 1.52

MCP TOOL SURFACE: `PluginMcpToolsInterface` descriptors take `toolset`, `visibility` (`always-on` | `discoverable`), `agentPolicy` (`allow` | `propose` | `suggest-only` | `refuse`) and `undo`; names must fit `[A-Za-z0-9_-]{1,64}` and descriptions 500 characters, a plugin gets one read-only always-on tool, and unprefixed names are deprecated. The new optional `PluginMcpToolsetsInterface` titles and describes a plugin's toolsets (WHIT-752, docs/design/MCP-TOOL-SURFACE.md §5.7).

Additive. A descriptor that already broke a budget (a name with a dot or over 64 characters, a description over 500 characters) is now refused at load; no plugin in this repository does.) ->

## 1.51

RECORD RULES: a record type may declare `rules` (`require`, an expression that must hold over the record as it will be, `when` it applies, and an English and Arabic `message`), and a field may declare `default`, `computed` and `lockedWhen`, all in the manifest expression language. Every expression is validated, and every `field` it names must be one of the record type's fields (WHIT-762).

Purely additive.) ->

## 1.50

MANIFEST RECORDS: `plugin.json` gains `records`, record types a workspace plugin keeps in the host's shared record store — fields of twelve types (text, numbers, money in minor units, dates, choices, links to people, units and other record types), an optional lifecycle of states and named moves, and read/create/edit/delete gated by permissions the manifest declares. Checked with the rest of the manifest by `Manifest\RecordTypeValidator`; `Manifest\PluginManifest::records()` reads them. An installed `Manifest\ManifestPlugin` refuses `records`, since only workspace plugins use the store (WHIT-761).

Purely additive.) ->

## 1.49

DOCUMENT EVENTS: `Hooks\Events::DOCUMENT_ISSUING`, where a listener may refuse a document with HookVetoException before anything is written, and `DOCUMENT_ISSUED` and `DOCUMENT_RENDERED` with their `.async` forms. Payloads carry ids, never field values. Every issued document now goes through the host's one issuing service, so these fire for documents a plugin issues too. `Render\DocumentRenderer::issue()` takes an optional origin key (issuing again with it returns the first document), and is deprecated in favour of `Documents::issue()`, which issues from a template the workspace publishes (DOCUMENT-AUTOMATION.md phase B). It keeps working and is removed in SDK 2.0.0.

Purely additive. On an older host the constants name events nobody dispatches.) ->

## 1.48

MANIFEST EXPRESSIONS: `Expression\Expression`, the closed expression language manifest rules, computed fields and conditions are written in — a JSON tree, one operator per object, no loops, no references outside the record, bounded by node, depth and step caps. With `Expression\ExpressionContext` for what it may read, `Expression\ExpressionError` for type and budget failures, and `Expression\ExpressionDescriber` for the English and Arabic words a person approving a rule reads. Held to `resources/expression-fixtures.json`, which the TypeScript twin in `@whity/features/expressions` passes too (WHIT-759).

Purely additive.) ->

## 1.47

PLUGIN MANIFEST: a plugin's declarations can live in `plugin.json`, format `whity.plugin/1` (`Manifest\ManifestValidator`, JSON Schema in `resources/plugin-manifest.schema.json`). Extending `Manifest\ManifestPlugin` with an empty class answers identity, requirements, permissions, roles, `blocks` screens, owned tables, data types and limits from the file, in the shapes the existing interfaces define, so the host registers them exactly as it registers PHP declarations. A subclass adds routes, hooks and migrations in PHP. The manifest is checked as a whole (a role may grant only declared permissions, a screen must be gated by one, a data type must live in a declared tenant table, every label carries English and Arabic, unknown keys are refused) and an invalid one refuses the whole plugin rather than loading part of it (WHIT-758).

Purely additive. Nothing changes for a plugin that doesn't use it.) ->

## 1.46

MCP TOOL CONTEXT: an authored tool's handler is called as `fn(array $arguments, Mcp\McpToolContext $context)`. The context carries the tenant the call is authorized in and the calling profile, so a tool can scope its queries the way a route handler does with its request. Before it a tool had no supported way to learn its tenant, and the only route was core's internal tenant state (#1419).

Purely additive. A one-parameter handler keeps working, since PHP ignores the extra argument; on an older host a two-parameter handler is called with one argument and fails, so a tool that needs the context should declare `^1.46`.) ->

## 1.45

MCP TOOL ANNOTATIONS: an authored tool descriptor (`PluginMcpToolsInterface`) may carry `annotations` — `title` plus the boolean `readOnlyHint`, `destructiveHint`, `idempotentHint` and `openWorldHint` of the MCP spec — and a route schema may carry `mcp_annotations` in the same shape to override what the host derives from the HTTP method. Clients read these to run reads without asking and to confirm before destructive calls. They are hints only: nothing about enforcement changes. Malformed entries are dropped, never passed on.

Purely additive. On an older host both keys are ignored.) ->

## 1.44

INLINE RUNS IN FLOWING TEXT: `Render\FlowDocument::paragraph()` and `Render\FlowDocument::heading()` take an optional `$runs` array, so a plugin can emit bold, italic and linked spans inside a paragraph instead of one undifferentiated string.

The gap: the CANVAS half of the designer has carried inline runs since it shipped — `TextRun`, with bold and italic over slices of a text element — and the FLOWING half never did. So a letter or a report, the very documents flow mode exists for, printed its emphasis away.

MIXED DIRECTION WAS ALREADY HANDLED, and is the constraint here rather than the feature. The renderer isolates opposite-direction runs in `<bdi>`, and the obvious implementation — escape the run, wrap it in `<strong>` — silently drops that, so a bolded Latin serial inside an Arabic sentence would stop being isolated the moment somebody bolded it. The isolate sits INSIDE the mark.

THE RUNS MUST RECONSTRUCT THE TEXT exactly when concatenated, and a mismatch is refused rather than repaired. `text` is what every plain-text consumer reads — `{{field}}` interpolation, the outline summary, the contents entry, an export — so runs that disagree with it would print one thing and export another, permanently and silently, and repairing it would mean guessing which half the caller meant.

AN `href` IS SCHEME-ALLOW-LISTED to http, https and mailto, because it is the one value in a body that is interpreted rather than displayed, and the flow HTML is loaded by a real browser in the render container in order to be printed.

Purely additive. A block without runs renders exactly as it always did.) ->

## 1.43

HAND-AUTHORED MCP TOOLS: `PluginMcpToolsInterface`, by which a plugin contributes tools it writes itself rather than tools the host derives from its routes.

The gap: every MCP tool was CRUD-shaped, one per endpoint, because derivation is all there was. Derived tools are the right default — near-zero authoring cost, and the list stays honest as routes change — but they can only ever describe an API surface. A workflow surface is a different thing: fewer tools, each carrying domain semantics, instructions and guardrails no route signature implies. Neither kind subsumes the other, and a platform hosting third-party plugins wants both.

A DESCRIPTOR MUST DECLARE ITS AUDIENCE — `requiredRole`, `requiredPermission` or an explicit `open: true`. A derived tool inherits its route's RBAC gate, and a route declaring no permission is visibly open in the route table and in the route-catalogue check; an authored tool has no route, so an omitted permission would be visible nowhere while being callable by every authenticated principal. A descriptor declaring none of the three is refused at load rather than defaulted.

A DERIVED TOOL WINS A NAME COLLISION, because a route-backed name is already published in the OpenAPI document and the generated clients, and letting an authored tool shadow it would leave two descriptions of one name disagreeing. `suppressesDerivedMcpTools()` is the deliberate way to take the name: it removes the competitor rather than hiding behind it, and it is scoped to the plugin's OWN routes so it can never silence core's or another plugin's.

A throwing tool costs its caller an error, not the dispatcher.

Purely additive. A plugin that does not implement the interface loads exactly as before and its routes are derived exactly as before.) ->

## 1.42

DISCRIMINATED SUB-FORMS: the `variant` and `variantCase` blocks. A form region whose SHAPE depends on another field's value — `variant` names a sibling input as its `discriminator`, each `variantCase` declares the value it answers to, and only the matching one renders.

The gap: a resource with type-dependent payloads had to be declared as one hidden section per type using `visibleWhen`, and hiding does not change what is submitted — a hidden input keeps its value and still sends it, on purpose, because the server is authoritative over what it accepts. So thirteen variants meant thirteen payloads at once. A discriminated union needs the branches that were not chosen to be ABSENT, which is a different meaning and therefore a different block rather than a flag on the existing one.

The cases are CHILD BLOCKS, not a `cases` prop, because a prop holding nested trees is invisible to every walker — including the host loader's ownership check, where an unwalked slot is a `source` that never got checked.

Sibling cases may reuse a field name: they are mutually exclusive, so `{kind:'number', value: 5}` and `{kind:'text', value: 'x'}` are the same field in two shapes, which is what a discriminated union is. A duplicate within one case, or one colliding with the enclosing form, is still refused.

Purely additive. Nothing declared before 1.42 changed.) ->

## 1.41

A RENDERING SEAM: `Render\DocumentRenderer`, resolved from the container, turning a plugin's structured content into a document. With it `Render\FlowDocument` (a builder — headings, paragraphs, tables, figures, generated contents/tables/figures lists, RTL and LTR), `Render\PageSpec`, and the two results: `Render\RenderedDocument` for bytes and `Render\IssuedDocument` for a first-class platform document with an id and an immutable artifact.

The gap this closes was total: the SDK had no rendering surface of any kind, so a plugin holding structured content — an invoice, a certificate, a statement of account, a compliance submission — either shipped JSON and asked someone to print a web page or built its own renderer. Neither is a plugin author's mistake; both are what a missing seam produces.

The signatures carry NO tenant id, which is a security property rather than an omission: the host reads the tenant and the actor from its own request-scoped context, so a document built from one tenant's content and filed in another's storage has no expression in this API.

VERIFICATION CODES ARE THE PLATFORM'S TO MINT. An issued document carries the same code a person-issued one does, placed by the host against the document's own id. FlowDocument publishes no way to author one, so a plugin cannot print a document that looks verified and resolves to nothing.

Purely additive. Nothing declared before 1.41 changed, and an instance with rendering disabled — the default — answers every call with `Render\RenderUnavailableException` rather than failing to load.) ->

## 1.40

THE FORM PRELOAD JOINS THE CONTRACT: `form.dataSource`, a `{method: 'GET', path}` spec the renderer has honoured since #949 and which the contract never declared.

NOT PURELY ADDITIVE, and the exception is the point. An undeclared prop is neither validated nor stripped — `BlockValidator::validateProps()` walks the DECLARED rules rather than the node's keys, and the loader's walk returns the node it was handed — so `dataSource` reached the client exactly as written, and its path was never checked against the routes the plugin registered. Alone among every endpoint a block can name: `submit`, every `source`, `inbox.actions` and every `rowActionList` were all ownership-checked.

So a tree that validated under 1.39 can be REFUSED under 1.40 — but only if its form preloaded a route the plugin does not own, or wrote a `dataSource` of the wrong shape. A declaration naming the plugin's own GET is unaffected, and now gets the version rewrite every other endpoint already got, which fixes the class of preload failure #957 traced to an unversioned path.

A minor rather than a major: nothing legitimate stops working, and the trees this refuses are the ones the ownership rule always claimed to cover.) ->

## 1.39

TIME-WINDOW TYPES: `TimeWindow\PluginWindowTypesInterface`, the contribution point for the KINDS of named period a deployment slices time into. #1070 puts a named, non-overlapping period that records can be scoped to and rolled up by — and that can be CLOSED, the way a set of books is closed — into core, because it is a primitive the platform did not have and everybody who needed one either built their own or did without. Two implementations of a period disagree the moment both exist, and nothing reports that they differ. THE VOCABULARY IS THE PART THAT CANNOT BE CORE'S. Two deployments slice time into words with nothing in common — one reasons in a crop year and the growing seasons inside it, another in a kiln campaign and the firing runs inside it — so a core enumeration would have to carry both and ship each deployment the other's. A plugin therefore declares KEYS and the defaults a tenant starts from, and an administrator ADOPTS one; declaring is a catalogue entry, never a write into anybody's tenant. BARE SLUGS ONLY, as with OU types: declare `growing_season`, get `acme:growing_season`. Two plugins may declare the same slug without colliding, and no plugin can mint a bare key, because the unprefixed namespace belongs to core and to the tenant's own vocabulary. NESTING IS DECLARABLE, BOUNDARIES ARE NOT. A declaration may name the type it nests inside — a sub-period sitting inside a period is structural and knowable — but it says nothing about when a period starts, how long it runs, or what fraction of its parent it occupies, because none of that is knowable and assuming it is the specific error this concept exists to avoid. Every boundary is authored per instance, in dates, by somebody who knows. A plugin may only nest inside its OWN declared types: it does not own another source's type and cannot know whether a given tenant adopted it. A malformed declaration costs that plugin its window vocabulary rather than one type — the one place this differs from the OU-type catalogue, and the nesting is why: the declarations are interdependent, so storing them one at a time would either reject a legal forward reference or leave half a hierarchy whose parents point at nothing. NO CONTRACT IS PUBLISHED HERE FOR THE CLOSE REPORT. What a close should say is still unfinished inside a period is contributed through the `time_window.close_report` FILTER HOOK rather than a typed interface, deliberately: the shape such an interface should take depends on an open question this release does not answer — what happens to a record mid-flight when its period closes — and publishing a vendored, version-pinned contract before that is publishing one that then has to break. Additive; every tree that validated under 1.38 still validates) ->

## 1.38

THE RULE VOCABULARY, GENERALISED OUT OF ROUTING: `Audience\AudienceRuleContext` and `Audience\AudienceRuleResolverInterface`. #999 adds NAMED USER GROUPS, and a group is not a membership table — it is one of these same rule expressions given a name and stored once, so that "the instructors" is ONE node referenced from many places rather than a thousand rows re-listed per place. A stored list goes stale the first time somebody is hired: it omits them, still renders, and still reports success. A rule includes them because they exist. The generalisation is a SUBTYPE, not a widening. `RoutingRuleContext extends AudienceRuleContext`, so every property a 1.37 resolver reads is still present with the same type — nothing became nullable — and every call site still compiles. A resolver that never touches the document, the route or the step declares `resolve(AudienceRuleContext)`, which satisfies BOTH interfaces from one body, and its kind then becomes usable as a group definition. The two alternatives were rejected for the same reason: making the routing fields nullable changes the type under plugin code already shipped, and passing zeros in them is a lie the type system would endorse. ONE REGISTRY STILL. `Routing\PluginRoutingRulesInterface` is unchanged and remains the only way to contribute a kind; there is no audience-only declaration, because a rule that can name a set of people can name the recipients of a step. Additive; every tree that validated under 1.37 still validates) ->

## 1.37

DOCUMENT ROUTING RULES: `Routing\PluginRoutingRulesInterface` joins the optional capability interfaces, with `Routing\RoutingRuleResolverInterface`, `Routing\RoutingRuleContext` and `Routing\ResolvedRecipient` as its contract. #947 item 3 puts a document routing engine in core, and the load-bearing decision is that a route STEP NAMES A RULE, NEVER A PERSON: the rule is resolved at send time, against the organisation as it stands then, so a unit created last week is included because it exists rather than because somebody remembered to add it. A stored recipient list omits it, the document still renders, every step still completes and the run reports SUCCESS — which is why the rule is the contract and the list is not offered. Core owns two kinds, `role` and `role_below_actor`, and both are generic in the strong sense: every deployment has roles and every deployment has a unit tree. Anything narrower is what one organisation happens to mean by "the next people" — a `supervisor` means three different things in three deployments — so it arrives through this interface instead of being guessed at in core. A RESOLVER RETURNS SUGGESTIONS AND WRITES NOTHING. It answers "who, and via which unit", and the host filters every profile against the ACTIVE MEMBERSHIPS of the tenant owning the route before a single inbox row exists — so a resolver, correct or buggy, cannot place a document in another tenant's inbox, and that check is not a rule every plugin author has to remember. `validate()` runs at authoring time and its message reaches the person composing the route verbatim; a throw from `resolve()` is plugin code misbehaving and its text is logged rather than shown. BARE SLUGS ONLY: declare `committee`, get `acme:committee`. Two plugins may both declare `committee` without colliding, and no plugin can mint a bare kind — so a step already stored naming `role` cannot be re-pointed by installing a plugin, which matters more here than in most catalogues because the step decides who receives a document. Additive; every tree that validated under 1.36 still validates) ->

## 1.36

THE DOCUMENT VIEWER: `documentViewer` joins `Frontend\Blocks\BlockContract`, declaring no `source` and no new prop-rule kind. #947 item 1 gave core an issued document — a record with an identity and one immutable artifact per render — and nothing in this contract could show one. A plugin whose record has an issued work order could link out to it at best, and a link out of a record is where the reader stops reading the record. COMPOSING WAS NOT AVAILABLE, and not for want of pieces. Every `source` and `recordPath` in this contract is ownership-checked against the routes the DECLARING plugin registered, so core's `/api/v1/documents/{id}` cannot be named by any plugin; the only composition that would work is a plugin republishing core's document reads through a route of its own, gated however that plugin chose. `ouScopePicker` already refused that trade for the OU tree and the refusal is worth more here, because the thing being republished is an audit record. So this type follows the same shape: no `source` prop at all, the host fetching core's own endpoints under the caller's session and the `documents:read` gate they already carry, and no prop with which to point it anywhere else. WHICH DOCUMENT is a `contextPath` (`documentIdFrom`) and there is deliberately NO literal twin. The `heading`/`text`/`badge`/`stat` rule — literal required, `...From` additive — exists because an unresolved binding should still render A title, a duller version of the right answer. Inverted here the fallback is not duller, it is A DIFFERENT DOCUMENT rendered with full confidence, so nothing renders until something has said which one and `emptyText` is what an author says in the meantime. WHICH ARTIFACT is the question a re-render creates, and the block answers it two ways. `artifactIdFrom` PINS one — the binding an append-only trail needs, so an event saying "this is what circulated on the 4th" can show what circulated on the 4th rather than what the document says today. Absent, the viewer shows the CURRENT artifact and says so on screen, with the count of the others and the way to reach them. Showing the newest SILENTLY was the alternative and is the one thing a viewer of an auditable record must not do: a corrected document then reads as though it had always said that. The renderer never falls back between the two — a pinned artifact that is not on the record is an explicit failure state, because quietly substituting the current one answers a question about the past with a fact about the present. NOT OFFERED, deliberately: a prop to hide the version history (a plugin deciding what a reader of an audit record may know is not a presentation choice), a prop to suppress the download (the bytes were already served), and any height/zoom prop (presentational, and the page's own aspect ratio is a fact the renderer can read). Additive; every tree that validated under 1.35 still validates) ->

## 1.35

THE GRAPH BLOCK: `flow` joins `Frontend\Blocks\BlockContract`, with a declared node ceiling (`Frontend\Blocks\BlockContract::FLOW_MAX_NODES`) and no new prop-rule kind. The whitelist covered tables, lists, timelines, inboxes, charts, forms, overlays and master-detail, and not one of its types could render a set of nodes and the edges between them. So anything modelling an ordered or branching process — a chain of steps, a state machine, a dependency graph — could be EDITED natively (`form`, `fieldArray`) and LISTED natively (`table`), while the DIAGRAM, which for that class of feature is usually the thing that makes it legible to a non-technical reader, was the one part every product had to ship as bespoke React. This is not a new renderer: core already runs `@xyflow/react` behind two screens, and both are the same composition the block reuses. ONE FETCH, AND ROWS THAT ARE NODES. `source` is an ordinary ownership-checked apiPath returning a collection, exactly as `dataTable`'s is, and a row IS a node. Edges are references off the node rows to OTHER nodes' ids — `edgeFromField` a predecessor pointer, `edgeToField` a successor pointer, either optionally holding a LIST so a step can branch — and with neither declared the nodes are a linear sequence in payload order, which costs an ordered process no edge modelling at all. A second source for edges was the obvious alternative and is deliberately not offered: it doubles the ownership checks and the loading states, and puts a join in the renderer that the plugin already made when it wrote the rows. A reference to an id no row declared is dropped rather than materialised, since a box the plugin never described, labelled with a raw id, is not information. READ-ONLY BY CONSTRUCTION, like `timeline`: no endpoint, no verb, nothing to submit. Editing is a form opened FROM a node, and the affordance is `nodeActions` of the SAME `rowActionList` kind `dataTable.rowActions` already uses — same validator, same renderer path — because a node's actions are a row's actions and a second spelling of one shape is two shapes that drift. Clicking a node runs its first `open` action; a diagram whose only affordance is a dropdown is one nobody clicks. THE NODE CEILING IS THE POINT OF DECLARING IT. #192 is open against the two existing graph screens because a canvas of several hundred boxes, most with no edges, has stopped conveying anything — and any block on the same renderer inherits that the moment a tenant's data grows. Carrying it silently would mean finding it in a plugin's production deployment, so the limit is in the contract and the behaviour above it is defined: draw the first `maxNodes` in payload order with the edges among them, and SAY on screen that the graph was truncated, because a partial graph that looks complete is worse than a tangle. `maxNodes` may LOWER the ceiling and not raise it: a plugin knows its labels are long or its target is a phone, which is knowledge worth applying, but it cannot know that 400 nodes are legible on every platform this tree may render on. Additive; every tree that validated under 1.34 still validates) ->

## 1.34

CONTEXT-AWARE `visibleWhen` and the `accessGate` container: a condition that can read the RECORD and the CALLER'S ACCESS, plus the `accessCheck` prop-rule kind and the first second child slot in the contract, `otherwise`. #883 made a record page describable and, in doing so, found the half it could not describe. `RecordPageShell` (#897) takes `main: {editor, readOnly}` — two renderings, and it picks — while `visibleWhen` matched a sibling FORM FIELD and nothing else. So a described record page rendered its editor unconditionally and a caller who may not write got a disabled Save button beside fully editable inputs: precisely the greyed-out form #882 exists to make unshippable. Three of the shell's properties followed from that one missing primitive — the read-only rendering, "which gate refused", and conditional notices. `visibleWhen` now names one of THREE subjects: `field` (a sibling input, unchanged), `from` (a master-detail reference — the record the page is about), or `access` (an `accessGate` id). It is also declared ONCE as a universal facet rather than type by type, so every block carries it. A facet only some types may carry is one that granular gating has to route around, and "some parts have permissions, not always everything is allowed" is the requirement this has to compose to. `accessGate` declares one question about the CALLER, publishes the host's answer under its `id`, and renders `children` when the answer is yes and `otherwise` when it is no. WHO ANSWERS IT is the whole design: `check` names a concrete `{method, endpoint}` request and the host resolves it through `POST /api/v1/me/permitted-actions` — the same route lookup feeding the same RoleChecker calls RbacMiddleware makes. A plugin therefore never states which permission gates a region, exactly as an `inbox` action never states the permission of the endpoint it calls, and there is no second copy of that answer to drift when someone re-gates the route. A permission SLUG was the shorter spelling and is deliberately not offered: `'permission' => 'acme:write'` beside a route gated on `acme:manage` hides a control the caller could have used, and nothing compares the two. TWO SLOTS RATHER THAN TWO NEGATED CONDITIONS. The pair could be written as siblings with opposite `visibleWhen` polarity, and that is the shape to avoid: conditions meant to be each other's negation drift, and when they drift it is the editable half that ends up showing. Declared as one node they cannot disagree — the same reason the shell takes both renderings as required props. hidden / read-only / editable composes as two NESTED gates: the outer on the read request with no `otherwise` (refused ⇒ absent), the inner on the write request with both. Nesting also yields #897's "first refusal wins" structurally, since an outer gate that refuses never renders the inner one. READING ACCESS DOES NOT RE-OPEN #895. #908 established that FACT bindings are guarded and CONTROL bindings are not; this is a control binding, and the seam is kept by construction rather than by rule. A gate's answer is published into a namespace of its own, which `resolveContextRef` — the single resolver behind `textFrom`/`valueFrom`/`labelFrom`/`hintFrom` and behind `defaultFrom`/ `params.from`/source tokens — does not read. `visibleWhen.access` is the only prop in the contract whose value names a gate, and all it can do is decide whether a subtree renders. So a page can ACT on what the caller may do and still cannot SAY it about the record. GET joined the methods `permitted-actions` accepts, because "may I see this at all?" is a read and is the only way the hidden state has an authority to ask. The endpoint's identity — allowed implies the middleware would admit exactly this request — is method-agnostic, so it promises no less than before. `otherwise` is the contract's first second child slot, and the slots are now DECLARED (`Frontend\Blocks\BlockContract::childSlots()`) rather than assumed, because several things walk a block tree and a walker that hard-codes `children` silently skips a slot — for the host loader that is a `source` that never got ownership-checked. Additive: every tree that validated under 1.33 still validates) ->

## 1.33

RECORD BLOCKS: `dataRecord` and `recordFields` join `Frontend\Blocks\BlockContract`, with the `recordPath` and `recordFactList` prop-rule kinds, plus optional `textFrom`/`valueFrom`/ `labelFrom`/`hintFrom` twins on `heading`/`text`/`badge`/`stat`. Every data-bound leaf in the contract assumed a COLLECTION at `source`, so a record page — the platform's standard for editing a record since #882 — could not be DESCRIBED at all, only hand-written in React. `keyValue` took literals baked into the declaration; `dataStat` yielded one scalar per block, so a twelve-field record header was twelve blocks and twelve fetches. `dataRecord` is the missing primitive: it fetches ONE resource, publishes it into the master-detail context under its `id`, and owns the loading and failure states for its whole subtree. It is a CONTAINER rather than a leaf so it can be all three at once, and publishing through the EXISTING context is what collapses the second gap into the first. `defaultFrom` and `params.from` already address a row as `{targetId}.{field}`; a record published under a `dataRecord`'s id is addressed the same way by the same resolver, so no second mechanism was invented for the page-level record. Its `source` is a `recordPath` — an owned apiPath that may carry `{token}` segments in that same addressing — which is how the block says WHICH record: from a `selector`, from the row an overlay was opened with, or from `{record}`, the one reserved name a host seeds with the record its ROUTE is about. A `selector` may not claim that name. The block does not fetch until every token resolves, because a half-substituted path requests a different resource than the one meant and would render it as the record. `fields` IS THE #895 GUARD, and it is the reason for this shape rather than a simpler one. #895: the roles record page derived "is this a global role" from `manageable` — the server's answer to "may YOU write this?" — and for a tenant-0 caller that is true of every role, so the system tenant, the one caller whose edit reaches every tenant, saw a deployment-wide role labelled "Your tenant's role". #897 made it unwriteable in TypeScript by splitting the payload into what the record IS and what the caller MAY DO, and refusing a fields type that carries a caller flag. A block tree is runtime data rather than a type, so the same split is enforced twice here. Structurally: a `dataRecord` publishes ONLY the fields its declaration names, so a payload's `manageable`, `canEdit` or `mayModify` is unreachable from the tree because it was never published — whatever it is called, and whether or not the author considered it. By name: a declaration that names one of #897's eleven caller-decision words as a fact, or binds one through a `...From` twin, is REFUSED and drops the feature, so the author who tries is told which word and why instead of watching it silently vanish. Matching is on a case- and separator-folded form, since the same flag arrives as `canEdit` from one serializer and `can_edit` or `is_editable` from another. `defaultFrom` and `params.from` are deliberately NOT guarded: seeding a control the server re-validates, or narrowing a fetch, is plumbing rather than a statement about the record, and #897 draws the line in exactly the same place. A guard that refused those would be refusing correct programs, and a guard that refuses correct programs gets removed. `recordFields` is the data-bound `keyValue` — a description list read from a published record. It carries no labels of its own: those were declared once beside the facts, because a record page shows the same field in more than one place and a label restated per placement drifts per placement. Additive; every tree that validated under 1.32 still validates, and the literal on each `...From` twin stays required so a record page has a title before its record arrives) ->

## 1.32

the ORGANIZATIONAL-UNIT SCOPE PICKER: `ouScopePicker` joins `Frontend\Blocks\BlockContract`, with the `ouScopeList` and `ouTypeKey` prop-rule kinds behind its `scopes` and `anchorType`/`memberType`. A form input whose value is a RULE over the OU tree rather than a pinned list of ids: `{unit, scope, type}`, where `scope` is one of `unit`/`subtree`/ `children` and is ALWAYS written. That is the whole shape decision — "this unit" and "this unit's subtree" are different answers, and a consumer must never have to infer which was meant from the presence of some other field. `type` is an OU type key from 1.30, filtering the set the scope resolves to; pinning the ids that set contains today is the parallel unit-id → kind map #822 exists to delete, and it goes stale the first time a unit is reparented, silently. The type declares NO `source`, and that is structural rather than a convenience. Every `source` in this contract is ownership-checked by the loader against the routes the declaring plugin registered, so a plugin cannot name `/api/ous` at all — a `referenceSelect` aimed there drops the whole feature, and the only way to satisfy the gate is to republish core's hierarchy through a plugin route, which is exactly the drift being prevented. So the host renderer reads the units and the vocabulary from CORE's own endpoints under the caller's own `ous:read` gate: a caller who may not read the org chart cannot build a rule over it, and a plugin has no prop with which to point the control anywhere else. `anchorType` and the value's `type` are deliberately separate: the first restricts which unit may ANCHOR the rule, the second restricts the set it resolves to, and "every department under a faculty" needs both. A `memberType` declared beside a `scopes` list of exactly ['unit'] is refused — a kind filter over the single unit the user just picked can only ever remove it. Additive) ->

## 1.31

WORKFLOW BLOCK TYPES: `timeline` and `inbox` join `Frontend\Blocks\BlockContract`, plus the `itemActionList` prop-rule kind behind `inbox.actions`. `timeline` is the easy half and was overdue: an ordered, append-only event list — actor, action, timestamp, optional note, optional from/to — data-bound to one ownership-checked `source` exactly as `dataStat` is. Every product on the platform with an audit trail was hand-rolling it, so the same history rendered differently on every screen. It declares no endpoint and no verb, so read-only is a property of the contract rather than a convention. `inbox` is the half with a seam, and where the seam falls is the whole design. Core has no notion of a task queue, so the ITEMS come from the plugin's own `source`. What core owns is which of the declared `actions` the caller may take on each item — and it resolves that from the ROUTE the action calls, with the same RoleChecker calls RbacMiddleware makes, through `POST /api/v1/me/permitted-actions`. An action therefore does NOT declare the permission its endpoint is gated on: that is not the plugin's to restate. A restated slug is a second answer to a question the route table already answers authoritatively, and it drifts the day someone re-gates the route and updates one of the two places. Resolving from the route makes "what the user is shown" and "what the middleware admits" the same computation rather than two computations that agree for now. `scopedPermission` is the one authorization fact a plugin CAN contribute, because it is the one the route table cannot express: the per-record predicate a handler applies inside the request, resolved at (`resourceType`, the item's id) through the resource-scoped grants of 1.17/1.22. It is an ADDITIONAL conjunct — the route gate is evaluated regardless — so it can only ever remove an action from the permitted set, never add one. That direction is chosen deliberately: a wrong declaration costs a user an affordance they had, and cannot cost a tenant an authorization it relied on. Declaring it requires `resourceType`, since a per-record check with no record silently becomes the tenant-wide check wearing the wrong name. The rejected alternative was to have the plugin's queue endpoint return the permitted actions per item. It is less code in core and it is exactly the failure the block vocabulary exists to prevent: every product re-deriving authorization beside the host's, each one drifting from the middleware in its own direction, and the drift only visible as a 403 after a click. Additive) ->

## 1.30

`Ou\PluginOuTypesInterface`, the organizational-unit TYPE contribution point. An OU carried no kind, so the only thing a plugin could filter its tree on was DEPTH — which names a different kind of unit on every installation (a single-campus institution has its faculties at depth 0, a multi-campus one at depth 1) and shifts the moment somebody inserts a parent above an existing unit. Slugs are declared BARE and the host stamps the plugin's prefix, so two plugins may both declare `clinic` and neither can mint a bare key — the unprefixed namespace belongs to core and to the tenant's own vocabulary. A declaration is a CATALOGUE ENTRY, not a write: it makes a key adoptable, and an administrator adopts it into their tenant explicitly, inheriting the declared label and rank as overridable defaults. Force-seeding instead would have been a cross-tenant write driven by an install-wide plugin. A malformed declaration costs that plugin the one type. Additive) ->

## 1.29

`PluginEventsInterface`, the audited-event contribution point, plus `Hooks\Events::forPlugin()` and the now-published namespacing rule `PluginNamespace`. The host's audit writer subscribed to a HARDCODED map of core event names, so a plugin's own domain events reached the platform audit trail never — an operator opening the one screen that answers "who did what" saw core's mutations and a silence where every plugin-side action had been. Both workarounds are worse than the gap: writing to `audit_log` directly puts a second writer on a table whose entire design is that it has one (no metadata sanitising, no tenant resolution, and nothing stopping a row that claims to be `user.deleted`), and a private activity table is a second audit surface in a second place nobody is looking at. A plugin now declares which of its events belong in the trail and the host records them through the SAME path core's go through. Names are declared BARE and the host stamps the plugin's prefix onto BOTH halves of the record — action `acme:task.completed`, target type `acme:task` — because an attributable action beside a target type of `user` still reads as something core did to a core record. The trigger is namespaced too, and that is the load-bearing part: the hook manager tells a listener nothing about who dispatched, so listening on the bare name would have written a row for EVERY plugin declaring `task.completed` whenever any one of them fired it, and an audit trail that records an event which did not happen is worse than one that records nothing. A declaration that throws or is malformed costs that plugin its subscriptions and costs core's own auditing nothing; the refusal is whole-declaration, because a plugin with half its events audited ships a trail that looks complete. The subscriptions are registered with the plugin's other hooks, so disabling a plugin removes them and re-enabling it restores them. Additive

## 1.28

`PluginJobsInterface`, the async-job contribution point. `JobInterface` has been public since 1.0 and the host's job registry has always taken a handler, but nothing DISCOVERED a plugin's — so the shipped `queue:work` worker knew only the core handlers and dead-lettered anything a plugin enqueued as "No handler registered for job". A plugin's only remaining option was to ship a `queue:work` of its own that re-registered the core handlers beside its own, which means the operator runs one worker per plugin and every one of them is a place core's own queued work can be duplicated or dropped. Declared names are BARE and the host stamps the plugin's prefix onto them, exactly as it does for resource types, health probes and settings keys: two plugins declaring `sync` get different canonical names, and no declaration can produce a `core.`-prefixed one. Submittability is declared separately and fails CLOSED, matching core — a handler the worker can run is not thereby reachable from the public submission API. A declaration that throws or is malformed costs that plugin its jobs and costs the worker nothing: it is the process that also delivers core's notifications and error alerts, so one bad plugin must not stop it. Additive) ->

## 1.27

`Testing\OfflinePluginHostConformanceTestCase`, the offline-host conformance kit. `Testing\TenantIsolationConformanceTestCase` proves a plugin's queries stay tenant-scoped; it says nothing about whether the plugin actually BOOTS under a real offline PHP host with no server framework behind it — no JWT/memberships/OU hierarchy, a single fixed device role, and a deliberately narrow SQLite dialect shim (the shape the Tauri desktop template's bundled FrankenPHP host runs plugins under). Every real gap that shim surfaced (a migration using `SERIAL` that SQLite silently mis-parses, an un-seeded `admin` role that left existing grant migrations silently inert, a route requiring a permission its plugin never declared) was found only by manually exercising a running host and watching it fail. This kit catches that class of defect in a plugin author's own CI, with no FrankenPHP process required: migrations apply cleanly against the same dialect shim; declared permissions are well-formed and every route's `requiredPermission` is one of them; a role granted one permission holds exactly that one and nothing else; and every declared hook runs cleanly on a synthetic payload — a generic `Throwable` fails the test loudly, since the real host's per-plugin error boundary would otherwise swallow it silently and ship the bug invisibly. Additive; a plugin ignoring it is unaffected) ->

## 1.26

UNDECLARED-REFERENCE LINTING: `Schema\UndeclaredReferenceLinter` and `Schema\ReferenceDeclarations`. With no foreign keys between plugin tables — the convention here, and the reason `blocks_delete` / `cascade_delete` are declared as data at all — nothing at the database level stops a delete orphaning a record's children. An adopter's schema had zero foreign keys and deleting a parent silently left its children pointing at an id that no longer resolved; the delete answered 200. The linter flags a `<something>_id` column that points at a table that really exists, carries NO foreign key, AND appears in NEITHER declaration list — "you have a relationship core cannot see". It deliberately does NOT flag an `*_id` column merely for lacking a foreign key: that rule fires on the intended design of nearly every plugin table, is muted within a day, and takes the credibility of the tenant linters with it. A schema with zero foreign keys passes completely, provided its relationships are declared. `tenant_id` is never flagged — that is a different invariant with its own two linters — and a column naming no known table is not treated as a reference at all. The escape hatch mirrors `@tenant-guard-ignore`: `-- @reference-lint-ignore: <reason>` on the column, with the REASON required, because a decision nobody wrote down is indistinguishable from a muted alarm) ->

## 1.25

PORTABLE WRITES: `Sql\Upsert`, and `Sql\SequenceAllocator` — the host-provided contract for "hand me the next number, and never hand the same one twice". `INSERT … ON CONFLICT … DO UPDATE … RETURNING` is the most repeated statement shape in an adopting plugin — one codebase carries 58 — and each one hand-builds four lists that must stay in step. `Upsert::tenantScoped()` builds them, and takes the tenant id as a REQUIRED separate argument that it writes into the value list AND prepends to the conflict target: an `ON CONFLICT (client_uuid)` where the intent was `ON CONFLICT (tenant_id, client_uuid)` is cross-tenant data loss written as an ordinary create, and it is now unrepresentable. `Upsert::unscoped()` serves declared-global tables, and its name is a declaration a reviewer can grep for. `buildSql()` is public, so nothing is hidden: the exact statement is inspectable, loggable and assertable. SequenceAllocator goes further than a helper and deletes the SQL entirely — a plugin that needs uniquely numbered records now declares nothing, migrates nothing and writes no SQL; it asks the host for a number, and the host allocates it in one statement with no read-then-write window for two clients to both observe. Gaps are possible and documented; duplicates are not) ->

## 1.24

the lifecycle WRITE contract: `DataType\DataTypeLifecycle` and the `DataType\LifecycleOutcome` it answers with. The host told adopters to route their lifecycle writes through it and then published only `DataType\DataTypeGuard` — read-only, deliberately, since its whole guarantee is that holding it confers no authority. So a plugin that needed to actually trash a record duck-typed a host-internal service: no contract, no compatibility promise, no obligation to keep its shape. Reads keep their guarantee — the guard is untouched and gains no mutators — and writes get a second contract instead of being smuggled into the first. The host binds it to the SAME object its generated endpoints authorize through, so an in-process call cannot skip a check the endpoint enforces: a type the caller may not read is UNKNOWN rather than forbidden, an action the type does not offer is refused, and the action's declared permission is resolved through the host's own checker. `$actorProfileId` is required for exactly that reason — it is the subject of the check, not a decoration. The outcome is the vocabulary the HTTP layer already publishes (`reason` as the stable key, `message` as the fallback sentence, `blockers`, and the status), so one branch serves both call paths. Bulk work is a LOOP over these calls; a bulk statement bypasses every guard, veto and hook at once) ->

## 1.23

PORTABLE SCHEMA PREDICATES: `Schema\SchemaInspector` and the `Schema\MigrationSchema` trait that puts it on `$this` inside a migration. The SDK asks every migration to be idempotent and the host runs them on PostgreSQL and SQLite, but `ALTER TABLE … ADD COLUMN IF NOT EXISTS` is a PostgreSQL extension SQLite rejects — so the moment a plugin adds a column to a table it already shipped, the author has to hand-write a driver-branching `tableExists()`/`columnExists()` over `information_schema` and `PRAGMA table_info`. That pair has been written four times in one session in a single adopter's codebase, identically each time, and a wrong answer gates DDL: it passes on the engine the author develops against and fails on the other one, at enable time, on somebody else's deployment. Written once here, proven on both engines, and correct in two places the hand-written copy is not — lookups are confined to the connection's own search path rather than matching a same-named table in any schema, and read from `pg_catalog` rather than the privilege-filtered `information_schema`. `addColumnIfMissing()`/`dropColumnIfExists()` go one step further and remove the branch entirely: the migration states the shape it wants instead of asking a question and acting on the answer. Additive; no SQL is hidden behind a builder, so the tenant-isolation guards still read every statement) ->

## 1.22

RESOURCE-SCOPED ROLE checks: the optional `$resourceType`/`$resourceId` pair 1.17 gave `Rbac\PermissionResolver::hasPermission()` is now on `Rbac\PermissionResolver::hasRole()` too. Host role resolution has honoured a resource scope since 1.17, but `hasRole()` asked the tenant-wide question regardless — so a role granted at ONE record through `resource_role_assignments` was resolvable and not askable, and reads as needing a schema change to `memberships` that it does not need. Additive: omitting them preserves 1.21 behaviour exactly, WC-712 §2) ->

## 1.21

plugin-declared SETTINGS: `Settings\PluginSettingsInterface`, by which a plugin contributes typed, validated, defaulted configuration keys to the HOST'S own settings store instead of rebuilding one as a private table with no declared keys and no validation. Host-namespaced under the plugin name the loader supplies, resolved through the same per-tenant ?? global ?? default chain as a core key, and published on the host's own settings screens only on an explicit `admin => true` opt-in — those screens are gated on core permissions, which are not the plugin's. Secret-shaped declarations are REFUSED rather than downgraded to a readable string, #713 item 1) ->

## 1.20

plugin-owned data types — Door 2 of the schema-driven admin surface: `Tenant\PluginTablesInterface` declares WHICH tables a plugin owns (the host stamps WHO owns them, from the plugin name the loader holds), `DataType\PluginDataTypesInterface` declares a record's lifecycle and its reference graph as DATA, and `DataType\DataTypeGuard` exposes the host's own guard evaluation so a plugin's custom delete route enforces through the same path the generated one does. Trashed and retired are kept distinct: reversible-and -pending-removal versus permanent-and-closed-to-new-references, WC-723) ->

## 1.19

status-page health probes: `Health\PluginHealthProbesInterface`, `Health\HealthProbeDefinition` and `Health\ProbeResult` — a plugin contributes a probe for a dependency it owns and the host samples and publishes it beside its own database/queue/scheduler/render probes, instead of the plugin inventing a second status surface nobody watches. Host-namespaced under the plugin name, so probes cannot collide or shadow a core one

## 1.18

plugin-declared resource types: `Rbac\PluginResourceTypesInterface`, the optional declaration that lets a plugin address a role grant at one of its own records instead of keeping a private grant table, WC-712 §2

## 1.17

resource-scoped resolution: `$resourceType`/`$resourceId` on `Rbac\PermissionResolver`, so a plugin can ask "may this caller act on THIS record?" — additive, omitting them preserves the previous tenant-wide answer exactly, WC-712 §2

## 1.16

read-only permission resolution: `Rbac\PermissionResolver`, the host-registered contract a plugin resolves from the service container to ask the SAME authorization question the host's RBAC middleware answers — membership gating, OU-ancestor inheritance, role hierarchy, live delegations, catalogue validation — instead of re-deriving it in hand-written SQL and drifting from what is actually enforced, WC-712

## 1.15

hook VETO contract: `Hooks\HookVetoException`, the one Throwable the host's per-plugin error boundary lets through. Paired with the host now running `*.deleting` → DELETE → `*.deleted` inside one transaction for tenants/OUs/roles, this lets a plugin refuse a deletion — or fail its own cleanup — and have the deletion rolled back rather than silently committed, WC-713

## 1.14

notification transport contract: the pluggable `Notification\NotificationTransport` channel contract plus the `Notification\NotificationMessage` and `Notification\SendResult` value objects — one contract for email/SMS/in-app/push delivery. Core ships the transport registry + a null/log transport; plugins contribute real ones, WC-notifications

## 1.13

`screen: 'embed'` frontend-feature value — the host iframes a plugin's own RBAC-protected GET route with zero host-application edits, WC-246 — plus real multipart file uploads for `screen: 'action'` fields, WC-247

## 1.12

optional theme-override contribution point: `PluginThemeInterface`, letting a plugin contribute design-token CSS variable overrides the host applies at render time. Same ownership model as data-bound block sources — the declared route must be one this plugin actually registered — and the host independently revalidates every returned key/value before it ever reaches a `<style>` tag, WC-242

## 1.11

`dataTable`/`dataList` inline client-side sort/filter/pagination: `dataTable.columns` upgraded to the new `dataColumnList` prop-rule kind (adds optional per-column `sortable`/`filterable` booleans), plus a shared optional `pageSize` on both leaves — purely additive, applies only to rows already fetched from the block's single verified `source`, WC-241

## 1.10

`chart` data-bound block type — bar/line/area/pie backed by the same `apiPath`-owned `source` trust boundary as `dataTable`/`dataStat`/`dataList`, plus the new `chartSeriesList` prop-rule kind for its semantic `{key, label, color: 1..5}` series set, WC-240

## 1.9

MCP prompt contribution point: `PluginMcpInterface`, WC-7abb732f

## 1.8

interactive block types: `form` container, 9 input leaves — `textInput`, `textArea`, `numberInput`, `select`, `checkbox`, `slider`, `dateInput`, `fileInput`, `colorInput` — plus `submitButton` and `actionButton`; new `inputName`/`selectOptions`/`submitSpec` prop-rule kinds; form-ancestor enforcement and per-form duplicate-name detection in the validator, WC-233

## 1.7

data-bound block types: `dataTable`, `dataStat`, `dataList` leaves with the new `apiPath` prop-rule kind — strict relative API path validation, WC-229

## 1.6

server-driven plugin-UI block contract: the platform-neutral `Frontend\Blocks\BlockContract` whitelist and the `Frontend\Blocks\BlockValidator`, plus the new `screen: 'blocks'` frontend-feature value, WC-225

## 1.5

multipart upload shapes: `Http\UploadedFile` and the additive `Http\Request::getUploadedFiles()` upload bag, plus the host-side `Http\MultipartParser`, WC-217

## 1.4

host CORE-version constraint declaration, `PluginRequirementsInterface::getCoreConstraint()`, gated against the host's core version independently of the SDK gate

## 1.3

tenant-isolation conformance kit: `Tenant\TenantPredicateScanner`, `Tenant\MigrationTenantColumnLinter`, and the shared `Testing\TenantIsolationConformanceTestCase` a plugin extends to prove its tenant tables and queries are scoped

## 1.2

frontend feature descriptor, `PluginFrontendInterface`, plus host-enforced route-level `requiredPermission`

## 1.1

requirements declaration, and `Sdk` itself

## 1.0

contract extraction
