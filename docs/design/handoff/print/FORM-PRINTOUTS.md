# Form printouts: engineering handoff (3.4)

A form response prints as a record; with an approval route it is also the certificate. Decisions FP.1–FP.12 in `00-decision-register.md`. Cards: `DocFormPrintout` (the long case), `DocFormPrintoutMore` (Arabic, other clients), `DocFormLooks` (three customised looks), `DocFormBlocks` (every block with its spec), `TplFormPrintStyle` (the settings).

## How it is built

1. **Auto layout.** Whity Render lays out any form response from the form's sections and questions using the blocks below and the workspace theme's `form` options. No template needed.
2. **Customise in the editor.** Turns the auto layout into a template (document kind `template`, record type `formResponse:<formId>`) made of the same blocks, which people rearrange. Templates keep the theme they were published with (E.44).
3. **Plans.** `form` options other than the standard layout apply only on paid plans and trials. When a trial ends, new printouts use the standard layout; existing PDFs are frozen and never re-rendered.

## Theme options (`DocumentThemeTokens.form`, in `handoff/editor/whity-document.ts`)

| Key | Values | Standard |
| --- | --- | --- |
| `header` | `letterhead` · `centred` · `bilingual` · `official` | `letterhead` |
| `officeDetails` | `decisionLine` · `strip` · `box` | `decisionLine` |
| `decision` | `topAndEnd` · `top` · `end` | `topAndEnd` |
| `sectionStyle` | `number` (A) · `mark` (B) · `eyebrow` (C) · `rail` (D) · `tab` (E) · `plane` (F) · `capitals` | `mark`; free workspaces always `mark` |
| `questions` | `stacked` · `twoColumns` (a template may set it per section) · `paper` | `stacked` |
| `longAnswers` | `countAndContinued` · `plain` | `countAndContinued` |
| `choices` | `allOptions` · `chosenOnly` (more than 8 options always chosen only) | `allOptions` |
| `yesNo` | `word` · `threeColumns` | `word` |
| `empty` | `collapseAndMark` · `hide` · `printAll` | `collapseAndMark` |
| `signatures` | `confirmedAndDrawn` · `confirmedOnly` · `withPaperLines` | `confirmedAndDrawn` |
| `approvals` | `list` · `cards` | `list` |
| `footer` | `{ reference: boolean; pageCount: true; marks: boolean; qrEveryPage: boolean }` | all on but `qrEveryPage` |
| `marks` | theme images (max 3, 8 mm tall) shown at the footer's end side | none |

### Following an organisation's own paper form (WHIT-1708)

Some offices accept a printout only when it looks like their approved form. These options together print one: a letterhead on every page, a boxed title, an "Office use only" box, every question as a grey row over its answer in one bordered grid, and the document control footer. Each works on its own too, and none changes a theme that doesn't set it.

| Key | Values | Prints |
| --- | --- | --- |
| `header: official` | | The name in English and in Arabic either side of the logo, the department under it and a rule, on every page |
| `titleStyle` | `plain` · `boxed` | `boxed`: the title in a grey box |
| `officeDetails: box` | | The committee's name, the date received and the approval number, empty until there is one |
| `sectionStyle: capitals` | | "SECTION 1: PROJECT DETAILS" |
| `questions: paper` | | The grid. Questions with one print group are label and answer cells under its row; three or more Yes / No questions, or ones with files, are a table; more than 6 options two ruled columns; the route's stages are the committee's blocks at the end |
| `font` | `sans` · `serif` | `serif`: Liberation Serif, which has the metrics of Times New Roman, and Noto Naskh Arabic |
| `answerStyle` | `plain` · `italic` | Arabic answers stay upright |
| `pageNumbers` | `pageOf` · `short` | `short`: 1-12 |
| `answerColor`, `fillColor` | `#rrggbb` | The answers, and the label cells |
| `department` | `{en, ar}`, up to 160 each | Under the logo |
| `stamp`, `logo` | one image each, as a mark | The approved document stamp, for the forms that switch it on; a logo for printed forms |
| `prints` | `{"form:<form key>": {committee, approvalLabel, control, stamp, layout}}`, and `certificate` or `template:<id>` with `{control, stamp}` | What belongs to one controlled document: up to 3 control lines of 80 (code and revision, reference, date) and `stamp: true`, and for a form the committee and the name of its approval number. Nothing carries over: a document the theme says nothing about prints none of them |

A paper form carries nothing its original doesn't, apart from the QR code: no byline, no decision line or block, no list of approvals, no "Confirmed in Whity". The reviewers' answers go in the committee's tables. A route with no stage that records a decision shows it only as the approval number in the office box.

When the online form asks in friendlier words than the paper, a question's `validation` holds the paper's: `printLabel`, `printHelp`, `printGroup` for the row over several questions, and `printOff` for a question that only the screen needs. Two sections split for the screen print as one when the second carries on the first one's print group.

With `empty: printAll` a paper form also prints the questions that were never asked, with empty cells, as the paper one does.

**Exactly the paper form** (WHIT-2158, owner's request of 27 Dec 2026). With `questions: paper`, a form's `layout` in `prints` draws the original cell by cell instead of working the grid out from the questions. It is `{lang?, skip?, items}`; an item is a `section` heading, a `note`, the `office` box, a row of `cells`, or `each` (its items once for every entry of a repeating question, up to `min` empty ones), and any item takes `if`. A cell has a `look` (`head`, `label`, `text`, `answer`), a width `w` in percent, `centre`, and `lines`, or `rows` of cells beside a label, or `sign` for a drawn signature. In a line, `**bold**`, `<<small>>`, `[[question=option]]` is a tick box and `{question|words when empty}` an answer; the full list of marks and values is in the comment on `src/Core/Form/Print/PaperTemplate.php`. The whole PDF prints in the layout's language. An answered question the layout neither places nor lists in `skip` prints after the form under "Further answers". The review printout keeps its own look, with room for notes.

`footer.qrEveryPage` prints a QR code beside the stamp. On the final document of a route it opens the public verification page, which names nobody and shows no answer. On any other printout it opens `/forms/responses/<id>`, which asks for a sign-in and shows the response only to its sender and to the people who may read responses.

**The same page for everything.** With `header: official` the frame (names, logo, department and rule at the top; marks, control lines, code, stamp and page number at the bottom; the typeface, a boxed title and bordered grey and white cells) is on everything the theme prints: the approval certificate, the editor's documents (letters, invoices, issued copies) and screen prints. An issued document's code moves from the end of the document to the footer. Address and tax lines from the letterhead print under the title, the reference and date in a row of cells. Three kinds keep their own look: paper narrower than 180 mm (receipts, A5), documents whose letterhead is turned off, and label sheets. A plugin's own PDFs are laid out by the plugin. A published template keeps the theme it was published with, so publish it again to change its page.

Whity Render has to be the same version or newer: an older one refuses these blocks.

## The approval certificate (`rule_config.certificate`)

A final document in the automatic layout opens on a one-page certificate. Its options sit on the route template's final document stage (`kind: finalise`), as `rule_config.certificate`; all are optional. There is no screen for them yet: set them through the API. Text is `{en, ar}` or one string.

| Key | Values | Default |
| --- | --- | --- |
| `title` | text, up to 80 | "Certificate of approval" |
| `issuer` | text, up to 160: who certifies | the workspace's name |
| `subject` | the key of the question whose answer is the subject | `project_title`, `title` or `subject`, else the form's title |
| `rows` | up to 4 of `{label, field}`, `{label, fields: [from, to]}` or `{label, text}` (the same on every certificate). `column` prints one column of a table's answer | the person who submitted |
| `valid_months` | a whole number, 1 to 120: how long the approval is valid from the day it was decided. Prints "Approval valid" with both days | none |
| `dates` | `{start, end?}`: the questions that ask when the work starts and ends. A start day that had passed when it was approved prints as the day of the approval, in the whole document; the end day always prints as the day the approval ends, counted from the issue and not from the start (`end` needs `valid_months`). The stored answers stay as written; the activity history and the certificate's page show staff both days | none |
| `signatures` | 1 or 2 of `{label, name?}`: the role (text, up to 80) and the person's name (one string, up to 64) | none |
| `layout` | `formal`: the formal certificate, below | the workspace's own frame |

`signatures` leaves a place to sign the printed page by hand: for each person the role, the name when given, and blank lines for the signature (15 mm clear) and the date. Nothing is signed on screen, and the stored PDF stays unsigned. To keep the certificate on one page with room to sign, a long one prints in smaller type and then leaves out the oldest approvals; the decision at the end of the printout (`decision`: `topAndEnd` or `end`) lists them all.

```json
{"certificate": {"signatures": [{"label": {"en": "Board secretary", "ar": "أمين سر المجلس"}, "name": "Awss Haddad"}, {"label": {"en": "Board chair", "ar": "رئيس المجلس"}}]}}
```

### The formal certificate (`layout: "formal"`)

One page set like a committee's own typed certificate (WHIT-2254), without the workspace's header, footer or list of approvals: the crest and centred lines, the verification code in the corner beside them where the workspace prints one, the title, a table of facts, the subject in quotation marks, the decision with its date and the day the approval ends, a statement, the conditions, and a line for each person's name and signature. The answers are bold and blue, the labels on light grey. Long answers set the whole page smaller, never on a second page.

| Key | Values | Default |
| --- | --- | --- |
| `header` | 1 to 4 lines under the crest, each text or `{field}` | the workspace's name |
| `subject_label` | text, up to 80: what the subject is called | "Title" |
| `rows` | up to 7, under the reference; `plain: true` prints the answer in ordinary black | the person who submitted |
| `valid_months` | prints "Valid Until" | none |
| `statement` | `{title, paragraphs}`, 1 to 6 paragraphs of up to 800 | none |
| `signatures` | 1 to 6 of `{label, name?}` | none |

It needs a Whity Render of render contract 8 or newer.

## What the print engine needs (block sheet 8)

1. **Section heading styles A–F** from `form.sectionStyle`; B draws two rounded squares (6.8 mm, 1.9 mm radius, 0.7 mm outline) and the number as vector shapes; D a row of bars; E and F a 10% tint.
2. **Tints and boxes:** a 10% tint of the print colour; a bordered box with a radius (decision block, office strip, signature cards, record card).
3. **Choice with every option:** ☒ / ☐ per option, chosen only above 8.
4. **Collapsing and hiding:** a section all N/A prints as one line; unanswered questions print "Not answered"; theme modes hide or print everything.
5. **Running header and footer:** page 2 onward; footer reference, "Page x of y", theme images, optional QR on every page.
6. **"continued":** a question whose answer breaks across a page repeats its number and question at the top of the next page.
7. **Word count** under answers with a limit.
8. **Signature row:** name, role and "Confirmed in Whity" beside the drawn signature image (captured on a touch screen, stored as SVG), on a line; a dashed line when none was drawn.
9. **Decision, approvals and office blocks** bound to the form's approval route; approvers who supervise the project are excluded and listed as "Not counted".
10. **Letterhead layouts:** centred, and bilingual (English and Arabic either side of the logo).
11. **Two-column questions** per section, as a borderless table with hairlines.
12. **Plan gate** on the theme's Form printouts tab (PlanGate on free workspaces).
13. **Nothing taller than a page refuses the printout** (WHIT-1370): a question, list or approvals block that fits on a page moves to the next page whole; one taller than a page splits between its rows, options or items under the question's "continued" line (item 6), a table repeats its header row and a single tall row splits its cell text, and an image or drawing taller than a page is scaled to fit it.

Everything else (headings, paragraphs, tables, facts grid, images, QR and barcodes, lists, callouts, dividers, page breaks) uses the blocks that exist.

## A worked example: a university ethics application

A university's ethics application is this surface with: `header: letterhead`, the crest as the logo, ISO 9001:2015 and the quality assurance mark as `marks`, references `IRB-EXU {order}/{meeting}/{year}` (human) and `ACUC-EXU …` (animal), nine sections, the committee approvals with supervisors excluded, and the faculty and dean recommendations as official-use questions. Its crest and marks live in its own workspace, not in the design system.
