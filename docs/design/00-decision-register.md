# Whity brand decision register

The brand is being rebuilt one stage at a time. A stage is locked before the next one starts. The decision board is the "Whity Brand Decisions" artifact. Production files were drawn from these numbers in stage 8, and the final guideline in stage 9. All nine stages are locked; a change now reopens the stage it belongs to and is recorded here first.

## Procedure
1. Logo: locked 28 Oct 2026
2. Colour: locked 28 Oct 2026
3. Type, brand and UI: locked 28 Oct 2026
4. Shape, space, depth: locked 28 Oct 2026
5. Icons, motion, voice: locked 28 Oct 2026
6. Document components: locked 28 Oct 2026
7. UI components: locked 28 Oct 2026
8. Files and templates: locked 28 Oct 2026
9. Final guideline: locked 28 Oct 2026

Later versions: 2.1 P2 components · 2.2 Document editor · 2.3 Plugin store (locked 31 Oct 2026; S.9–S.12 added 2 Nov) · 2.4 Home (locked 2 Nov 2026) · 2.5 Page patterns and People (locked 2 Nov 2026) · 2.6 Forms (locked 2 Nov 2026) · 2.7 Ease of use and Documents and routing (locked 2 Nov 2026) · 2.8 AI and agents (locked 2 Nov 2026) · 2.9 Workspace, billing and settings (locked 2 Nov 2026) · 3.6 Themes (decided 19 Nov 2026) · Accounting in core (decided 21 Nov 2026) · Everything in core, pay for seats, volume and outside services (decided 21 Nov 2026) · My workspaces and @handles (decided 22 Nov 2026) · Appointments you can rely on (decided 25 Nov 2026) · Customer area (decided 25 Nov 2026)

## Stage 1 · Logo (locked 28 Oct 2026)

### The mark
The mark is built from one module, m, which is the width of the blue edge.

| # | Decision | Locked value |
| --- | --- | --- |
| 1.1 | Proportion | Both planes are 8 m square. The sheet is offset 3 m up and to the right (offset ÷ side = 0.375). |
| 1.2 | Corner radius | Outer radius 2 m, inner (window) radius 1 m, concentric. The ring is exactly 1 m at every angle. |
| 1.3 | Edge (the module) | 1 m, which is 2px at 24px and matches the Tabler icon stroke. |
| 1.4 | Corner shape | Circular arcs, the same as CSS border-radius. |
| — | Canvas | 12 m square, 0.5 m padding, live area 11 m. |

Overall ratio: side 8, offset 3, radius 2, edge 1.

### The wordmark
| # | Decision | Locked value |
| --- | --- | --- |
| 1.5a | Weight | Readex Pro 600, outlined from the variable font. |
| 1.5b | Letter spacing | −1% (−10 units per letter). |
| 1.5c | Dot on the i | A rounded square. Its side equals the stem width and its corner radius is ¼ of the side. |
| 1.5d | Letter corners | Outside corners are rounded to ¼ of the stem (0.36 m at cap height 8 m). Inside corners stay sharp. |

### The lockup
| # | Decision | Locked value |
| --- | --- | --- |
| 1.6a | Word size | Cap height 8 m (equal to the plane side), x-height 6 m. The baseline is the platform's bottom edge and the cap line is its top. |
| 1.6b | Gap | 3 m from the sheet's right edge to the leftmost point of the W. |
| 1.6c | Stacked lockup | The mark is centred over the word, 3 m apart, at the same cap height. |

### Small sizes and clear space
| # | Decision | Locked value |
| --- | --- | --- |
| 1.7a | Small sizes | Pixel-fitted cuts below 24px. The 16px cut is side 11, offset 4, edge 2, radius 3 (in px). The 20px cut is side 14, offset 5, edge 2, radius 3.5. The master is used from 24px up, where m = 2px. |
| 1.7b | Clear space | 3 m around the live area. |
| 1.7c | Minimum size | The horizontal lockup is at least 20px tall on screen (word cap height 13.3px) and 6 mm in print. The mark alone can go down to 16px. |

### Colourways and app icon
| # | Decision | Locked value |
| --- | --- | --- |
| 1.8a | On dark | The platform and edge are #59a0f9, the window is white and the word is #f2f3f5. |
| 1.8b | App icon | A Whity Blue tile with the mark in white and the window knocked out. The same tile is used for the PWA icon, the social avatar and large favicons. |
| 1.8c | Mark in the tile | The tile is 18 m and the mark's live area is 61% of it (3.5 m margin). |
| 1.8 | Set | Exactly five colourways: colour, reversed, on brand, one colour ink, one colour white. The one-colour versions knock the window out. |

### Rules
- Every corner is ¼ of what it ends: the planes, the dot and the letter stems.
- Every gap is the step of 3 m: the offset, the lockup gap and the clear space.
- Every height in the lockup is a mark measure.

## Stage 2 · Colour (locked 28 Oct 2026)

### Brand and ground
| # | Decision | Locked value |
| --- | --- | --- |
| 2.1 | Whity Blue | #0961bb, oklch(0.5 0.16 255). White text on it is 6.1:1. |
| 2.2 | Blue on dark | #59a0f9, oklch(0.70 0.15 255). It is 7.4:1 on the dark page. Buttons on dark take a dark label. |
| 2.3 | Greys | Pure grey (chroma 0), so they stay neutral under any tenant colour. |
| 2.4 | Page ground | #eeeeee, oklch(0.95), under white cards. |

### Status colours
| # | Decision | Locked value |
| --- | --- | --- |
| 2.5a | Structure | Each status has three tokens: a fill (with its own label colour), a text colour and a tint. Error and destructive are one token. |
| — | Success | Fill #0a7e3a with a white label. Text #087736. Tint #e0fae4. On dark: #5ac576, tint #14361d. |
| 2.5c | Warning | Fill #f2b036 with a dark label (#1a1206, 9.7:1). Text #9a5505. Tint #fef4df. On dark: #f7b83d, tint #432f07. |
| — | Error | Fill #cc2827 with a white label. Text #c2181d. Tint #fceeec. On dark: #f66d67, tint #4f1a18. |
| 2.5b | Info | Neutral: fill and text #555555, tint #f0f0f0. On dark: #aeaeae, tint #262626. Blue is kept for action and the brand. |
| — | Text contrast | Every status text colour passes 4.5:1 on both white cards and the #eeeeee page. |

### Contrast fixes
| # | Decision | Locked value |
| --- | --- | --- |
| 2.6 | Secondary text | #696969, oklch(0.52). It is 4.7:1 on the page and 5.5:1 on cards. |
| 2.6 | Input border | #929292, oklch(0.66). It is 3.1:1 on cards. Card borders and dividers stay light (#e5e5e5) because they are decorative. |

### Charts
| # | Decision | Locked value |
| --- | --- | --- |
| 2.7 | Categorical series, light | Main colour #0961bb, amber #f7a224, sky #91dbf2, plum #9d2398, green #35aa76, graphite #3a3a3a. |
| 2.7 | Categorical series, dark | #59a0f9, #f7a224, #91dbf2, #d25bcb, #53c48e, #858585. Graphite changed from #b7b7b7 on 28 Oct 2026 (version 2.1): beside green it was ΔE 5.3 under deuteranopia, below the 8 floor; #858585 gives 12.9 and stays above 3:1 on the dark card. |
| 2.7 | Contrast between series | The smallest OKLab difference is 0.08 under deuteranopia and protanopia. |
| 2.7 | Rules | Series 1 is always the tenant's main colour. Ordered (sequential) data uses lightness steps of the main colour. |

### Tenant colour rules
| # | Decision | Locked value |
| --- | --- | --- |
| 2.8a | Contrast | Pick a white or near-black label, whichever passes 4.5:1. Lower the lightness only if neither passes. The admin sees what changed. |
| 2.8b | Derivation | One colour goes in. The rest is derived from its hue: on dark at L 0.70 (chroma up to 0.15), the plane at L 0.30 (chroma up to 0.10), the tint at L 0.96 (chroma up to 0.03). Each can be overridden. |
| 2.8c | Demo tenant | Burnt orange #b74c05, oklch(0.55 0.154 45), replaces teal in all partner and demo templates. Its derived set is #e97c47 on dark, #4f1c00 plane and #feeee7 tint. The user disliked the teal. |

## Stage 3 · Type, brand and UI (locked 28 Oct 2026)

### Faces
| # | Decision | Locked value |
| --- | --- | --- |
| 3.1 | Brand headlines | Readex Pro 600 for the site, slides, document titles and social posts. Body text stays in Noto Sans. The product's own screens use Readex Pro only when the workspace's theme chooses it (TH.6, 19 Nov 2026); the Whity default keeps Noto Sans. Arabic document titles use its Arabic design (E.35). |
| 3.2 | Product, English | Noto Sans. |
| 3.3 | Product, Arabic | Noto Sans Arabic. |
| 3.4 | Codes, IDs, keys and code | Geist Mono. |

### Sizes
| # | Decision | Locked value |
| --- | --- | --- |
| 3.5a | Product scale | Caption 12, text 14 (default, = shadcn text-sm), large 16, card title 18, section 20, page title 24 px. 11px is the absolute floor and is used only for counters and badges. |
| 3.5b | Brand headline scale | Steps of 1.25 from a 16px body: 16 · 20 · 25 · 31 · 39 · 49 px. |

### Weights and line heights
| # | Decision | Locked value |
| --- | --- | --- |
| 3.6 | Body and component text | 400, line height 1.5 (Arabic 1.7). |
| 3.6 | Labels, buttons, tabs, table headers | 500, line height 1.25 (Arabic 1.5). |
| 3.6 | Product titles | 600, line height 1.25 (Arabic 1.5). |
| 3.6 | Key numbers | 600, tabular figures, line height 1.2. |
| 3.6 | Brand headlines | Readex Pro 600, line height 1.1 for large and 1.25 for small. |
| 3.6 | Mono | Geist Mono 400 or 500, line height 1.5. |
| 3.6 | Other rules | No 700 in the product. Letter spacing is 0 except brand headlines (−1% to −2%) and uppercase labels (+6%). |

### Arabic rules
| # | Decision | Locked value |
| --- | --- | --- |
| 3.7a | Size | Arabic is set at the same size as Latin (100%). The user chose this over the recommended 110%. |
| 3.7b | Digits | Western digits 0–9 in every language. |

## Stage 4 · Shape, space, depth (locked 28 Oct 2026)

### Round 1 (locked 28 Oct 2026)
| # | Decision | Locked value |
| --- | --- | --- |
| 4.1 | Density | Buttons and inputs are 36px tall (small buttons 28px for toolbars and tables). Table rows are 44px. Gaps between groups are 16px. Spacing stays on a 4px grid. |
| 4.2 | Corners | The ¼ rule: a control's radius is ¼ of its height (9px at 36, 7px at 28). Cards are 12px and dialogs 16px. |
| 4.3 | The plane | Used in three places: the main button, approved agent work and a hovered clickable card. It is a hard 3px offset down-left that lifts to 5px on hover and never mirrors in RTL. Waiting proposals stay dashed and flat. |
| 4.4 | Floating layers | Menus, popovers, toasts and dialogs use a soft two-layer shadow. The plane is never used for floating layers. |

### Round 2 (locked 28 Oct 2026)
| # | Decision | Locked value |
| --- | --- | --- |
| 4.5 | App shell | Sidebar 240px, collapsing to 56px. Reading pages (forms, settings) are capped at 1280px and centred. Tables and boards may use the full width. |
| 4.5 | Gutters and grid | Page gutters are 24px on desktop and 16px on phones. Cards have 16–20px of inside padding. 12 columns with 24px gaps. |
| 4.5 | Breakpoints | Tailwind's: 640, 768, 1024, 1280, 1536. The sidebar collapses below 1024 and becomes a drawer below 768. |
| 4.5 | Reading width | Forms at most 720px; text at most 68 characters per line. |
| 4.6a | Cards | 1px #e5e5e5 border, no shadow. |
| 4.6b | Focus | A 2px Whity Blue ring with a 2px offset. |
| 4.6 | Tables | Horizontal lines only (#ececec). No zebra stripes and no vertical lines. Numbers are right-aligned in tabular figures. The header row is #f7f7f7. |
| 4.6 | Dividers | 1px #ececec inside cards; 1px #e5e5e5 between page regions. |

## Stage 5 · Icons, motion, voice (locked 28 Oct 2026)

### Icons and motion
| # | Decision | Locked value |
| --- | --- | --- |
| 5.1 | Icon set | Tabler outline. The agent icon becomes Tabler's robot face; today it is a plug. |
| 5.2 | Icon weight | Rendered stroke of 1.5px at 16px (stroke-width 2.25 on 16px icons) and 2 at 20 and 24px. 16px is the default beside 14px text; 20px in touch navigation; 24px in headers and empty states. |
| 5.3 | Motion timing | Fast 120 ms (hover, press), base 180 ms (state changes), slow 250 ms (things entering), on one ease-out curve, cubic-bezier(0.2, 0, 0, 1). Reduced motion shows the end state only. |
| 5.4 | Approve animation | Set down: the dashed edge turns solid blue and the plane slides in underneath, 200 ms. Undo plays it backwards. |

### Voice
| # | Decision | Locked value |
| --- | --- | --- |
| 5.5a | English | Plain and direct. Address the reader as "you", use active verbs, and make buttons say what happens. No exclamation marks. "We" only on the website and in docs. |
| 5.5b | Arabic interface | Simple Modern Standard Arabic in short sentences, reviewed by a native speaker. |
| 5.6a | Agent messages | Describe the action: agent named by role, then who it acts for, then what it did or proposes. No "I", no feelings. |
| 5.6b | Agent names | By role (Billing assistant, HR assistant). No human first names and no "Whity AI". |
| 5.7 | Errors | Say what happened and what to do. No apology, no blame, one next step. Technical detail and a copyable reference go behind "Details". |

### Words
| Use | Avoid |
| --- | --- |
| agent, assistant (named by role) | AI employee, copilot, bot, magic |
| approve, ask first, allowed, scope | autonomous, hands-free, set and forget |
| platform, workspace, app | suite, solution, ecosystem, synergy |
| Buttons that name the action, such as "Issue invoice" | Submit, OK, Confirm, Proceed |
| Built on Whity | Powered by AI, AI-first |

Other rules:
- Sentence case everywhere.
- Western digits, money in the workspace's currency with its own decimals (designs use US dollars: $301.60, CU.1), dates as 27 Oct 2026 (27/10/2026 where space is short), 24-hour times.

## Stage 6 · Document components (locked 28 Oct 2026)
These are the building blocks for everything Whity Render prints. They were shown on an A4 tax invoice for the demo tenant, Example Bakery (burnt orange).

### The page
| # | Decision | Locked value |
| --- | --- | --- |
| 6.1 | Margins | 16 mm on all sides of an A4 page, leaving 178 mm of content width. US Letter and A5 follow the same rules. |
| 6.2 | Letterhead | Tenant logo, address and tax number at the start side; title, number and date at the end side. |
| 6.3 | Tenant colour | Used on the document title only. Everything else is ink, so documents print and fax cleanly. A theme may extend it to headings (E.45, 31 Oct 2026). |
| 6.4 | Languages | Either language can lead, chosen per customer: Arabic with English labels (layout mirrors) or English with Arabic labels. Latin values inside Arabic are isolated with bdi. |

### Inside the document
| # | Decision | Locked value |
| --- | --- | --- |
| 6.5 | Type | Body Noto Sans 9.5 pt, labels 8.5 pt, title Readex Pro 600 at 22 pt, codes in Geist Mono. |
| 6.6 | Line-item table | A strong rule under the header and hairlines between rows. No zebra stripes, no grid. |
| 6.6 | Totals | End-aligned block 46% wide. Only the grand total is bold, with a 1.5 pt rule above. The amount is written in words under it in both languages, in the document's currency (dollars and cents in designs, CU.3). |
| 6.6 | Numbers | Tabular figures, end-aligned, to the currency's decimals (US dollars: 2, CU.1). |
| 6.7 | Footer | The JoFotara stamp, reference and "Page x of y" at the start side; the QR code ("Scan to verify") at the end side. |
| 6.7 | Continuation pages | A small running header (logo, number, "continued"), the table header repeated, "Carried forward" at the foot, and totals on the last page only. |
| — | Legal fields | Every legal field comes from tenant settings. Confirm the required invoice fields with an accountant and the JoFotara specification before shipping. |
| 6.8 | Document set | All four groups are in scope for stage 8. Sales: quote, invoice, receipt, credit note (the Tax invoice and the fiscal credit note come through the JoFotara integration plugin; owner, 2 Nov 2026, changed 21 Nov 2026, AC.22). Accounts: statement, payment reminder, delivery note. People: payslip, employment letter, leave approval. General: report, letter, purchase order. 80 mm thermal receipts come later. |

## Stage 7 · UI components (locked 28 Oct 2026)

### Inventory
- 56 components in 8 groups: Foundations, Actions, Inputs, Navigation, Data display, Feedback and layers, Agents, Platform.
- 41 are P1: what the Front Office demo, approvals and account flows need.
- Each component is marked as already in the design system, already in packages/ui (restyle), or new.
- The full list is on round 1 of stage 7 on the decision board. It is the stage 8 build order.

### Shared looks
| # | Decision | Locked value |
| --- | --- | --- |
| 7.1 | Secondary buttons | Outline: white with the 3:1 #929292 border. The main button is the only filled one and the only one with the plane. Ghost and destructive buttons are also available. |
| 7.2 | Inputs | Outlined, 1px #929292 on white, 36px tall, corner radius 9px. |
| 7.3 | Selected state | Tint: the derived tint (L 0.96) as the fill, with text in the main colour. Tabs are underlined in the main colour. No solid fill for the selected state. |
| 7.4 | Status badges | Tinted pills: the status tint as the background, with the status text colour. |

### Agent components and the data table
| # | Decision | Locked value |
| --- | --- | --- |
| 7.5a | Proposal | Summary first: one line saying what will happen and how much, two examples, then "Show all" for the details. It always shows the permissions used and the undo window. Approve, Edit and Decline. |
| 7.5b | Approvals inbox | One at a time: a queue of proposal cards ("1 of 4 waiting"). The user chose this over the recommended list with bulk approve. |
| 7.5c | Undo | A 10-second toast with Undo, then Undo stays on the activity item for the tool's undo window (for example 30 minutes for email). |
| 7.6 | Table selection | A checkbox column. When rows are selected, a bar rises at the foot showing the count, the money total and the actions. |
| — | Actor chip | Shown on everything an agent did or proposes: the role name, the robot face and the person it acts "for". People get initials; the system gets the mark. |
| — | Proposal states | Waiting: dashed and flat. Approved: solid, on the plane. Declined: grey with the title struck through. Expired: grey with "ask again". Undone: dashed again with "undone by …". |
| — | Scope grant | Off, Ask first or Allowed for each permission. An agent never exceeds the person who granted it, and changes are logged. |
| — | Agent run status | Running ("Reading 48 invoices"), Waiting for approval, Done, Failed (with what to do next). |
| — | Data table | 44px rows, sticky header, sort on click. A row opens a side drawer; the row menu sits at the end. Empty, loading (skeleton rows) and error states. A totals row for money columns. |

## Stage 8 · Files and templates (locked 28 Oct 2026)

### Built 28 Oct 2026
- Design system v2.0 draft published: logo files, tokens and components rebuilt from stages 1–7.
- `Doc` component (Whity Render): A4, A5 and US Letter pages to the stage 6 rules; either language leads; continuation pages (14 rows on page 1, 20 after, totals on the last page only, "Brought forward" and "Carried forward"); amount in words for the document's currency in English and Arabic (CU.3); `--doc-accent`, the tenant's print colour, the same in light and dark mode.
- Sales documents: quote, tax invoice (English leads, Arabic leads, and a two-page version), credit note and A5 receipt. They tell one story: QUO-0318 → INV-1042 ($301.60) → CN-0012 ($98.60) → RCT-0207 ($203.00).
- Accounts documents: statement of account (running balance, ageing), payment reminder (short letter, overdue invoices only, sent by the Billing assistant with approval) and delivery note (no prices, signed on receipt).
- People documents: payslip (earnings and deductions in separate columns, net pay in words, leave balance beside the totals), employment letter (Arabic leads, salary in figures and words, QR to verify) and leave approval (balance before and after, approval trail from the audit log).
- General documents: a two-page sales report (summary, key numbers, chart, tables, notes), a business letter and a purchase order.
- New parts: `DocPages` (letters and reports), `DocTable`, `DocKpis`, `DocBars`, and the `aside` slot beside the totals.
- The P1 components from the stage 7 inventory, built or upgraded: tenant logo slot, tooltip (on every icon button), text fields with counter and read-only, combobox, radio group and mixed checkbox, date and date range, money input, one-time code, search field, tenant switcher, language and theme switch, data table (selection, bulk bar with money total, sort, row menu, totals row, loading, empty and error), avatar, description list, timeline, toast with Undo, confirm with typed name, drawer, menu and popover, approvals queue, undo bar and document preview. The action proposal now shows two changes then "Show all", and the undo window.
- 10 icons added (87): sort arrows, chevron up, minus, zoom in and out, light, dark and system. A menu icon followed in stage 9 (88).

### Choices made while building (follow the locked rules; not separately decided)
- The JoFotara stamp is in ink, because 6.3 keeps the tenant colour on the title only.
- The stamp and QR appear on page 1 only; continuation pages carry the reference and page number.
- The quote has no stamp (not a tax document); its QR opens the quote online to accept it. The receipt has no stamp; its QR checks the receipt.
- Continuation pages open with a "Brought forward" row.
- Space between blocks is 5 mm on A4 and 3.5 mm on A5.
- Charts on paper are grey with the one bar that matters in ink, values on the bars and no legend, because 6.3 keeps the tenant colour on the title only. On screen, charts use the chart palette.
- Documents an agent made or sent say so in the footer, with the person it acted for (payment reminder, report, leave approval).
- HR documents (payslip, employment letter, leave approval) carry a QR to verify instead of a wet signature where the approval happened in Whity. The employment letter keeps a signature and stamp row because institutions expect one.
- Working days in examples run Sunday to Thursday.
- Calendars start on Saturday and grey Friday and Saturday as the weekend (the Jordan convention); both can be changed per tenant.
- Inputs accept Arabic-Indic digits and the Arabic decimal mark and store Western digits (3.7b).
- Tooltips appear after 500 ms on hover and at once on keyboard focus; they name things and never hold information needed to finish a task.
- Toasts sit at the bottom end corner. Errors and toasts that need action stay until dismissed.
- Agents never get a human face or photo: their avatar is the robot face on the tint. The system's avatar is the mark.
- Typing the name to confirm is kept for the biggest destructive actions (deleting a workspace, revoking every agent); anything that can be undone uses Undo instead of a confirm.
- The drawer is 480 px wide and covers the screen under 768 px.
- 700 weight removed from the tenant logo styles (stage 3: no 700 in the product).

### Still open in the inventory
- None for P1: the agent activity filter and the collapsed and mobile app shell were built in stage 9. P2 and P3 items stay planned (see section 17).

### To check before shipping
- The Arabic amount in words, with an Arabic-speaking accountant.
- The required invoice and credit note fields, against the JoFotara specification.

## Stage 9 · Final guideline (locked 28 Oct 2026)

### Published
- Design system v2.0 final: this register, the README and sections 01–17 (16 Documents and 17 Components new), every section rewritten from this register; 78 component, screen and document cards plus the cover; tokens, handoff files, logo files, social images and the motion clip.
- Brand guidelines PDF 2.0: 65 landscape A4 pages, built from the same sections, with the logo, colour, type, shape and document figures and real renders of the screens and documents.
- The cover: the mark's two planes at cover scale on the 24 grid (platform with the blueprint plus-grid, the sheet blank), a plane-deep block and an ink slab; the name in Readex Pro 600; "A blank sheet, on the platform beneath it."
- Social images redrawn with the v2 mark: the link preview (a sheet on the grey ground, Readex Pro headline, lockup bottom-start) and the avatar (the app icon tile, mark inside the inner 61%).
- The set-down motion clip re-recorded from the v2 components (proposal with its undo window).

### Fixes found while checking v1 content against the register
- Dark-mode control border (`input`) raised to oklch(0.52 0 0), 3.3:1 on the card, so every control border passes 3:1.
- Logo size tokens follow stage 1: horizontal lockup at least 20 px tall, the mark switches cut at 24 px, clear space 25% of the mark height (Flutter constants too).
- The Tailwind theme (`handoff/web/theme.css`) carries the stage 2–4 tokens: tint, status text and tint colours, divider, table header, chart 6, plane shadows, `shadow-float`, control radii, the display face, the plane lift and the blueprint grid.
- No 700 weight left in the component styles.
- Action proposal: the expired state (grey, "Ask again") and the undone state (dashed again, "Undone by …") added beside waiting, approved and declined.
- App shell: the 56 px rail with tooltips from 768 to 1023 px, and a drawer with a menu button under 768 px.
- Agent activity: filter by agent.
- Plan names and prices in cards replaced with placeholders, as stage 5 words require.
- The agent icon is the robot face everywhere (old wording removed from the Icon card and README).
- From the independent check against this register: the label on the main colour is pure white (#ffffff, 6.1:1, decision 2.1), not #fafafa; selected text on the dark tint is the main colour on dark (#59a0f9, 5.1:1; the partner's #e97c47, 4.9:1), decision 7.3; the 20px brand headline tracks −1%; the 700 font files and Geist Mono 600 are no longer declared; empty-state icons are 24px (5.2); menu items have 8px corners (¼ of 32); `Money` shows the currency's symbol or code with its decimals ($312.00, CU.2); the branding screen derives the whole tenant set from one colour (`Whity.tenantTheme`, decision 2.8); the stale v1 wording in the Button, Mark, Lockup, Icon, Actor chip, Badge, Tabs, Menu, Branding, Money and Page header READMEs was corrected.

### Values set while building (follow the locked rules)
- Large controls are 40px, for a single call to action; corners 10px (¼ rule).
- The stacked lockup's minimum height is 48px (the horizontal stays at 20px, 1.7c).
- Menu and popover items are 32px tall with 8px corners.
- "Bold" in documents (the grand total, 6.6) means weight 600, since 3.6 allows no 700.

### Rule for later changes
- Change this register first, then the files, then republish the guideline and bump its version (2.1, 2.2 …).

## Version 2.1 · P2 components (28 Oct 2026)
Stage 7's P2 items, built to the locked stage 7 rules. Asked and decided on 28 Oct 2026:

| # | Decision | Locked value |
| --- | --- | --- |
| 2.1a | Dark chart graphite | #858585 (see 2.7). |
| 2.1b | Charts in Arabic | Time and values run left to right in both languages, like the numbers on them. Titles, legends and the table view follow the page direction. |
| 2.1c | Command palette | ⌘K (Ctrl K) searches records, pages and actions; the last row always asks an agent, dashed like every agent sheet, and the agent comes back with a proposal to approve. |
| 2.1d | Plan gate | A feature outside the plan shows greyed behind a card naming the plan. Owners get Upgrade and Compare plans; everyone else gets "Ask an owner". Never hidden. Plan names and prices stay placeholders. |

### Built
- Actions: button group, split button (one plane under the main pair), toggle group (pressed = the tint, 7.3).
- Inputs: phone input (+962 default, regional list, grouped as read, landlines 8 digits and mobiles 9 in Jordan, stored as E.164), file upload (dashed drop area, progress, done, error with Try again).
- Navigation: command palette, stepper (3–6 steps; "Step n of total" under 600px).
- Agents: agent run status (running with progress and Stop, waiting dashed with Review, done, failed with the next step and Try again; a compact pill).
- Platform: plan gate.
- Data: bar, line and donut charts on the 2.7 palette, series 1 the tenant's main colour; bars ≤24px with a 4px rounded end, 2px lines, 8px end dots with a 2px ring, one value labelled, a tooltip on every mark, "Show as table" on every chart, one axis only, a donut folds past six slices into "Other".
- Still planned: tag input and signature (P3).

## Document editor (version 2.2, locked 29 Oct 2026)
A Notion-, Gutenberg- and Google Docs–inspired editor for whity-core's Document designer (A33, `/admin/documents`). The design system designs it and defines its components (cards in every state, specs, the TypeScript contract for the document model and props, a TipTap/ProseMirror handoff); the Whity team builds the working editor. Decided one part at a time, starting 29 Oct 2026:

| # | Decision | Locked value |
| --- | --- | --- |
| E.1 | Deliverable | Design-system definition: components, states, rules and contract. Implementation by the Whity team. |
| E.2 | Surface | Blocks (Notion/Gutenberg) on a continuous sheet, with an A4 page view (Google Docs) for what Whity Render prints. |
| E.3 | First version | Merge fields, comments and suggestions, rich blocks. Live collaboration (cursors, presence, version history) comes later. |
| E.4 | Agent edits | Agents write as suggestions: dashed, attributed ("Billing assistant for Amro"), nothing lands until a person accepts. |
| E.5 | Formatting tools | A fixed Google Docs–style toolbar, plus the selection bubble and the / menu. |
| E.6 | Comments and suggestions | Cards in a margin rail beside the text they belong to; a drawer list under 1024px. |
| E.7 | Default view | By document type: templates and anything Whity Render prints open in the page view; notes and wiki pages open continuous. Either can switch. |
| E.8 | Block chrome | Hovering any block shows + and a drag handle in the margin; selecting a table, image, callout or embed shows its own toolbar above it. |
| E.9 | Publishing | Templates have a draft and a published version: edits stay a draft until Publish (the one main action), and Whity Render and agents use the published version. Notes and wiki pages save live, with no Publish. |
| E.10 | Mode without edit permission | Suggesting: they propose changes and comment, and someone who can edit accepts, the same as agents. |
| E.11 | Dark mode | Papers (the A4 page view) stay white, like what prints; notes and wiki (the continuous sheet) follow the theme. |
| E.12 | Preview with a record | Fields show the record's values; comment highlights and suggestions are hidden so the pages look as they will print; the rail says so; read-only until Show fields. |
| E.13 | Block catalogue (v1) | Text, Heading 1–3, Quote, Code · Bulleted, Numbered, Checklist (3 levels) · Callout · Toggle, Columns (2), Divider, Page break · Table, Image (half, wide, full; caption), File · Record and Chart (live), Signature and stamp. |
| E.14 | Callouts | Two kinds: Note (grey) and Important (warning tint), so the success and error colours keep meaning state. |
| E.15 | Tables | Document tables: rows, columns, a header row, end-aligned numbers. Data stays in records and comes in as a Record or Chart block; no databases inside documents. |
| E.16 | Live values | Record and Chart blocks are live in the editor; each PDF freezes the values at the moment Whity Render made it. |
| E.17 | Plugin blocks: rendering | Plugins can add their own blocks. A Verified plugin is a signed declaration, drawn with the Whity SDK components by Whity's block renderer; publishers' own JavaScript never runs in the app. Other screens run in a sandboxed frame, sized by the editor. Security: `VERIFIED-PLUGINS-SECURITY.md`. |
| E.18 | Plugin blocks: printing | A plugin block needs a print view for Whity Render to be used in templates or anything that prints; without one it's available in notes and wiki pages only. |
| E.19 | Plugin blocks: plugin off | The block shows a placeholder ("Needs the Delivery Tracker plugin", with Enable for admins), its data stays in the document, and a template that contains it can't be published. |
| E.20 | Plugin blocks: inserting | A group per plugin in the / menu and + inserter, with its name and logo, after Whity's own blocks; searchable like the rest. |
| E.21 | Saved blocks: sync | People can select several blocks and save them as one block. When saving they choose Synced (editing it once updates every document that uses it) or Copy (inserts a copy people change freely). A synced block can be detached into a copy. |
| E.22 | Saved blocks: sharing | The creator picks Only me or Everyone in the workspace; owners and admins manage the workspace library. |
| E.23 | Saved blocks: per-document parts | In a synced block, the creator can mark text or fields as filled per document (a signer's name, a date); the rest stays synced. Merge fields work inside. |
| E.24 | Saved blocks: packaging | Workspace-only in v1; exporting a saved block as a plugin block comes with the plugin SDK work. |
| E.25 | Highlight | One highlight colour (the sky series at 40%), so colour never carries meaning in a document that may print in black and white. |
| E.26 | Merge field chips | The field's plain name on the tint ("Customer name"); the path (`customer.name`) on hover; one character for the caret. |
| E.27 | Missing values | Preview flags a missing value on the error tint. Whity Render leaves an optional field blank and won't issue a document with a required field missing; fiscal fields are required. |
| E.28 | Markdown shortcuts | On for everyone; ⌘Z straight after turns the shortcut back into what was typed. |
| E.29 | Accepting suggestions | Anyone who can edit the document accepts or rejects suggestions, including an agent's; each decision is logged with their name. |
| E.30 | @mentioning an agent | The agent replies in the thread; anything it changes in the document arrives as a suggestion. |
| E.31 | Agent context | When asked inside a document, an agent reads the document and the records its fields and blocks point to, within its own and the person's permissions. |
| E.32 | Unprompted agents | Agents suggest changes only when asked, or by a routine an owner sets up (for example, checking templates against new tax rules each month); always as suggestions. |
| E.33 | Body size on screen | 16px in the continuous sheet (a step up from the app's 14px); the page view uses stage 6's 9.5pt. Headings Noto Sans 600 at 24, 20 and 18px on screen and 14, 12 and 10.5pt on paper; the title alone is Readex Pro. |
| E.34 | Full width | A per-document Full width switch for wiki pages with wide tables; the 760px sheet (616px of text) is the default. |
| E.35 | Arabic document titles | Readex Pro 600 in its Arabic design, so 3.1 (document titles in Readex Pro) holds in both languages; the brand ships the Arabic subset (`readex-pro-arabic-600.woff2`). The Arabic invoice and every Arabic title follow. Product screens still never use Readex Pro. Asked and decided 29 Oct 2026. |
| E.36 | ⌘K in the editor | With text selected, ⌘K adds a link; with no selection it opens the command palette, as everywhere else (2.1c). Asked and decided 29 Oct 2026. |
| E.37 | Publish checks | Publishing a template is blocked by: open suggestions, a block whose plugin is off (E.19), a block without a print view (E.18), or a field the record type doesn't have. The check lists each with a way to fix it. |
| E.38 | Synced blocks in templates | Editing a synced saved block updates drafts, notes and wiki pages at once; a published template picks up the change at its next publish, so what prints never changes without a person publishing it. |
| E.39 | Comment highlight | Comments mark their text with the warning tint and a warning underline, on screen only; it never prints and isn't the highlight colour (E.25). |
| E.40 | Barcode block | A Whity block: Code 128, EAN-13 or Code 39, with the value typed or a merge field and the text under it optional. Ink only, sized in mm in the page view. Group "Whity" in the / menu. Added when the editor replaced the Document designer's canvas mode. Asked and decided 29 Oct 2026. |
| E.41 | QR code block | A Whity block: a value or a merge field as a QR, with an optional caption. Distinct from the document's verification QR in the footer (6.7), which stays automatic. Asked and decided 29 Oct 2026. |
| E.42 | Maths block | A block (and an inline `math` node) for formulas in TeX, rendered with KaTeX on screen and in print. Group "Basic". Asked and decided 29 Oct 2026. |
| E.43 | Label sheets | A document kind `label`: a sheet (A4, Letter) divided into a fixed grid of labels, each one the same blocks with fields; Print fills one label per record or per row of an uploaded CSV. It opens in the page view and never in the continuous view. Replaces the canvas mode's labels and certificates; a certificate is a one-label sheet. Asked and decided 29 Oct 2026. |
| E.44 | Document themes | A document's look comes from a theme: Whity's standard theme, a plugin's, or the workspace's own, which a document can override for the print colour and the letterhead only. No personal themes. A theme is a closed set of values (print colour, letterhead logo and lines, and the options in E.45-E.47), never CSS; everything else follows stage 6 and E.33. Inheritance: Whity standard, then a plugin theme, then the workspace theme, then the document. The print colour defaults to the workspace main colour (2.8). A published template keeps the theme it was published with until it's published again (as E.38). See `DOCUMENT-THEMES.md`. Asked and decided 31 Oct 2026. |
| E.45 | Accent on headings | A theme option, off by default: Heading 1-3 in the print colour as well as the title. This relaxes 6.3 ("title only") for themes that choose it; the owner's decision, against the recommendation to keep 6.3. Asked and decided 31 Oct 2026. |
| E.46 | Title face | A theme option: the document title in Readex Pro 600 (default, 3.1 and E.35) or in Noto Sans 600 (Noto Sans Arabic 600 in Arabic). Product screens still never use Readex Pro. Asked and decided 31 Oct 2026. |
| E.47 | Large print | A theme option: an 11pt body in print with headings scaled by the same steps as 6.5 and E.33; Arabic stays at 100% of the Latin size (3.7a). Asked and decided 31 Oct 2026. |

Parts: 1 shell (locked 29 Oct, cards EditorShell) · 2 canvas (locked 29 Oct, cards EditorShell, EditorPageView) · 3 blocks (locked 29 Oct, cards EditorBlocks, EditorBlockChrome) · 3b plugin and saved blocks (locked 29 Oct, card EditorCustomBlocks) · 4 inline (locked 29 Oct, card EditorInline) · 5 inserting (locked 29 Oct, card EditorInsert) · 6 collaboration (locked 29 Oct, card EditorCollab) · 7 agents (locked 29 Oct, card EditorAgents) · 8 typography (locked 29 Oct, card EditorType). All parts locked 29 Oct 2026; compiled into version 2.2. E.40–E.43 added on 29 Oct 2026 with the engineering survey (M0), when the editor was chosen to replace both modes of the existing Document designer; they have no cards yet.

## Plugin store (version 2.3, locked 31 Oct 2026)
The pages where a workspace finds, installs and manages plugins (A41). Guideline section 19; cards in "Templates · Plugin store".

| # | Decision | Locked value |
| --- | --- | --- |
| S.1 | Where | In the app first (A41, `/admin/plugins/store`). A workspace installs declarative plugins into that workspace. A code plugin is install-wide, for the whole deployment, and only an operator installs it. A public marketplace site reuses the same pages later. |
| S.2 | Billing | Paid plugins are billed through Whity: one invoice from Whity, which takes the marketplace cut and pays publishers. Prices show as `[price]` until decided. **21 Nov 2026 (BM.16):** Whity's own paid plugins are only those that connect outside services; third-party publishers may still sell feature plugins in the store; BM.14 binds only Whity's own work (owner 21 Nov 2026, section 33 Q10, "Accept all"). |
| S.3 | Who installs | Declarative plugins: anyone in the workspace whose role has `plugins:install` (S.9). Code plugins: operators only, from the system tenant. Agents can't install directly; with "Ask first" it becomes a proposal like any other action (7.5). |
| S.4 | Trust | Verified and By Whity badges, the permissions a plugin asks for, "used by N workspaces" and its last update. Everything else is labelled Not verified, with a plain warning that its code runs on the server once it's on. A code plugin whose exact version the Whity store reviewed is labelled Verified too, with "Reviewed on app.whity.dev on [date]; its code runs on your server" (8 Nov 2026, VERIFIED-PLUGINS-SECURITY.md 4.1). No ratings or reviews until there are enough installs for them to mean something. |
| S.5 | Agent tools on install | Every tool a plugin adds starts on Ask first; read-only tools may start Allowed. An admin changes modes afterwards in MCP tools, like any other tool. |
| S.6 | Updates | A Verified declarative plugin's update installs automatically; one that asks for new permissions or new outside domains waits for an admin's approval, and the old version keeps running meanwhile. A code plugin only ever updates by hand. Every update is in the audit log. |
| S.7 | Uninstall | The plugin's data is kept 30 days; reinstalling in that time restores everything, then it is deleted. Its blocks show the plugin-off placeholder (E.20) meanwhile. |
| S.8 | Trials | A paid plugin may offer a free trial; the publisher sets the length. Billing starts when it ends, with a reminder before it does. |
| S.9 | Install and upload | Two permissions: `plugins:install` installs from the store (declarative plugins in a workspace; code plugins only in the system tenant, S.3); `plugins:upload` (operators) uploads a .zip of unreviewed code. `plugins:read` sees the pages. Decided 2 Nov 2026 against the built app; narrowed 3 Nov. |
| S.10 | Sidebar | One sidebar item, Plugins. Its page has two tabs, Store and Installed, which keep their own routes (`/admin/plugins/store`, `/admin/plugins`). |
| S.11 | Operator tools | Upload plugin and Reload plugins sit in a ⋯ menu on the Installed tab, for `plugins:upload`. Store sources and their access tokens move to Settings › Advanced. A failed plugin's error and stack trace are in its details drawer, collapsed. |
| S.12 | State after install | Verified declarative and By Whity plugins are active once installed (the Access step is the consent). Anything Not verified installs turned off, with Turn on on the Done step. |

Values set while drawing, open to change:
- Third-party plugins are named for their job, "[Job] for Whity" or a plain name. Names starting with "Whity" are kept for first-party products.
- Trust marks: By Whity in the primary colour, Verified in the success colour, Sandboxed in muted grey with a lock. "Adds" chips on every tile: Screens, Document blocks, Agent tools (primary tint), Fields, Connects out.
- Install is one dialog with a Stepper: Access, Plan (paid only), Set up (only if the plugin declares settings), Done. Outside domains always show in a warning row.
- Installed states: Active, Trial, Update waiting, Failed, Turned off; uninstalled plugins sit under "Recently removed" for the 30 days.

## Home (version 2.4, locked 2 Nov 2026)
The page people land on after signing in, replacing the `/dashboard` placeholder and the Dashboard link to server statistics. Decided 2 Nov 2026, from the Whity team's inventory of the built app:

| # | Decision | Locked value |
| --- | --- | --- |
| H.1 | One home | Everyone lands on `/dashboard`, the sidebar's Dashboard. It is built per person: it shows only the cards for what that person can see and do. System-tenant operators also get the platform cards of the admin dashboard. |
| H.2 | What leads | **Waiting for you**: one list merging Inbox documents and agent Approvals, **urgent first, then newest, as in the Inbox** (M.43; it was oldest first), with the decision buttons inline. A row is approved in place only when the whole change is shown there, stays inside the workspace and can be undone; anything else opens. |
| H.3 | Server statistics | `/admin/stats` becomes **System**, under Platform, for system-tenant operators only. Its numbers also feed the operators' cards on the home. |
| H.4 | Cards | Installed apps can each add one card to the home. People can hide cards but not rearrange them (v1). **Owner, 19 Nov 2026 (SDK decision D5, "Fold into widgets"):** the home card folds into the dashboard's widgets (H.5). A new app adds a `stat` widget instead; an existing app's card is shown as a widget, and `PluginHomeCardInterface` is deprecated and goes in SDK 2.0. |
| H.5 | Apps on the dashboard (SDK 1.115) | **Owner, 17 Nov 2026:** apps add setup points to Finish setting up (each opens the app's setup step or screen, done by the app's own check) and widgets of four kinds, stat, list, chart and actions, built from blocks, several per app. People hide, show, move and resize the cards and widgets from their apps, for themselves in each workspace; this replaces H.4's "not rearrange". A widget that fails shows one calm line and never stops the page. |

Values set while drawing, open to change:
- The title greets the person by first name with the time of day; the description gives the date, the workspace and their branch.
- Waiting for you shows at most six rows, then "and N more". Decisions are inline outline buttons (Approve beside a ghost Decline or Reject; Open when the item needs reading), so the home has no filled main button. When nothing waits, it collapses to one line.
- Owners and admins see "Finish setting up" until it's done: logo and colour, team, an agent, the tax number (invoices need it) and a plan.
- App cards: the app's logo and name, one number, a few lines, at most one chart; ⋯ has Hide from home and Open; hidden cards are listed at the foot with Show. A card shows only the person's scope.

## Finishing the app (versions 2.5–2.9, planned 2 Nov 2026)
Every screen in the Whity team's web app inventory (develop at `01db4bcd`, 1 Nov 2026) gets a design by 2.9.

| # | Decision | Locked value |
| --- | --- | --- |
| V.1 | Order | 2.5 page patterns and People · 2.6 Forms · 2.7 Documents and routing · 2.8 AI and agents · 2.9 Workspace, billing and settings. The inventory's problems (raw ids, missing confirmations, untranslated strings, kit violations) are fixed in the version that draws each screen. |
| V.2 | Depth | Each screen is drawn in its main state. Loading, empty, error, read-only and access denied are drawn once as patterns (2.5), and each screen's README names its own versions of them. |
| V.3 | Arabic | One Arabic card per version, the busiest screen mirrored; every README lists the Arabic labels. |
| V.4 | Delivery | Register, cards and sections are published every version; the guidelines PDF and the handoff zip are rebuilt once, at 2.9. |

## 2.5 Page patterns and People (locked 2 Nov 2026)
Patterns every later version reuses, then the People screens. Decided 2 Nov 2026:

| # | Decision | Locked value |
| --- | --- | --- |
| P.1 | Row click | Things with history and settings (people, roles, workspaces) open a full record page with its own address. Small things (a group, a delegation, a tag, a unit) open a side drawer. |
| P.2 | Record page | A header with the name, status and key facts, then tabs: Overview, Access, History. |
| P.3 | Editing | Fields are edited where they are. A sticky bar with Discard and Save changes appears as soon as something changes, and leaving asks first. |
| P.4 | Confirming | By how undoable it is. Undoable: it happens at once with Undo. Hard to undo: a dialog that names the consequence. Security-sensitive or irreversible: the dialog plus typing the name. |
| P.5 | Tabs above a list | **Owner decision (WHIT-2261):** as in the Inbox. The tabs are the top row of one card, the line crosses the whole card, choices about the list stand at the end of that row, and the list is inside. No card inside the card. On a phone the card runs from edge to edge. Record pages, drawers, dialogs and pages made of several cards keep plain tabs. |

Values set while drawing, open to change:
- The sidebar follows the built app's groups in sentence case; only the current group is open, the others fold to their label (`AppShell` nav groups take `collapsed`).
- People are always names with avatars, never ids; units, roles and dates are words. History is written in sentences, never event codes.
- A changed field gets the primary ring and a "Was …" note; the save bar names the changes.
- Filter buttons tint and name their value when set. Status lists use a segmented switch.
- Inbox states are words the app composes and translates: Your decision, To review, For your information, You approved, You rejected, Returned to you.
- A role's Access tab is a grid of areas by See, Create, Change, Delete, Approve; built-in roles are read-only with Duplicate to change.

## 2.6 Forms (locked 2 Nov 2026)
Form Builder, the forms catalogue, filling in, the public form and My submissions (A34). Decided 2 Nov 2026:

| # | Decision | Locked value |
| --- | --- | --- |
| F.1 | Builder | The form as it will look, with questions edited in place on a canvas; the selected question's settings (type, required, help, logic, who sees answers) in a side panel. |
| F.2 | Filling | Short forms on one page. A form with sections shows them as steps with a Stepper, saving a draft as people go. |
| F.3 | Public form | The workspace's brand leads (logo and colour); a small "Built on Whity" in the footer. |
| F.4 | Responses | Each form has Questions, Responses and Settings tabs. Responses shows a summary per question, then a table; a response opens as a record with its routing. |

Values set while drawing, open to change:
- Sections carry a bar in the main colour; a selected question gets the primary ring and a small toolbar (move, duplicate, delete); conditional questions show an "Only if …" pill.
- The settings panel includes "Save the answer to", mapping an answer to a field on a record.
- Prefilled answers show as a summary from the person's profile, not as fields to retype. Drafts save on the server.
- The Forms page shows cards, drafts first under "Continue where you left off". My submissions shows where each submission is.
- Public form states: sent (with a reference), closed (with a way to reach the workspace), not available. Buttons name the action ("Send application").

## Ease of use (version 2.7, locked 2 Nov 2026)
Company infrastructure and management screens are used mostly by people over 50. These override earlier values where they differ.

| # | Decision | Locked value |
| --- | --- | --- |
| A.1 | Size | Product text 15px (was 14px, 3.5a); nothing below 13px (was 11px); controls 40px (small 32, large 44; was 36, 28, 40); table rows 48px (was 44); control corners stay ¼ of height (10px). Printed documents and the editor sheet are unchanged. |
| A.2 | Actions | Common actions are visible, labelled buttons. Icon-only buttons always have a text label on hover and focus. ⋯ holds only rare or destructive actions. |
| A.3 | Plain words | Management screens speak in plain words. Permission codes, ids and stack traces appear only when the person turns on **Show technical details** (a personal setting, also on the page where codes matter). |
| A.4 | Applies to | Everything designed so far is updated (home, store, 2.5, 2.6, components) and every screen from 2.7 on follows it. |

## 2.7 Documents and routing (locked 2 Nov 2026)
The library and document record, templates, notes and wiki, route templates and the flow editor, and circulation (A30–A32). Decided 2 Nov 2026:

| # | Decision | Locked value |
| --- | --- | --- |
| D.1 | Areas | Library, Templates, Route templates and Notes and wiki stay separate sidebar items, each its own page. |
| D.2 | Flow editor | A top-down flow: stages stacked with arrows; branches (approved, rejected) side by side under their stage; the selected stage's settings in an inspector beside it. |
| D.3 | Circulation | A tab on the document record. Record tabs: Document, Routing, History, Verification. `/admin/document-routing/[id]` redirects to the Routing tab. |
| D.4 | Library | A rail of saved-search folders (Created by me, Awaiting me, Starred, collections and the rest) beside a list or grid, as built. |

Values set while drawing, open to change:
- Route stages: done green with a check, current in the main colour with a ring, next grey; each shows the people reached, the rule and the time.
- Your decision: an optional note seen by everyone on the route, then Approve (main), Reject, Return to the sender, Forward to someone else, and one sentence on what happens next.
- Routes are described in one sentence in the route list. Flow editor branches are labelled on their arrows; the inspector shows how many people a stage reaches today.
- A document's SHA-256 checksum appears only with Show technical details (A.3).

## 2.8 AI and agents (locked 2 Nov 2026)
Whity's own agents, outside AI apps connected to Whity, and what AI can do (A20–A23). Decided 2 Nov 2026:

| # | Decision | Locked value |
| --- | --- | --- |
| AI.1 | Naming | **Agents** are Whity's own agents. **Connected AI apps** (was AI principals) are outside apps (Claude, Cursor, ChatGPT and others) signed in to Whity. The sidebar's AI group: Agents, Connected AI apps, What AI can do. |
| AI.2 | New agent | Start from a preset: a gallery of ready agents (Billing assistant, Stock assistant and others); pick one, adjust it, done. Blank is the last card. |
| AI.3 | Agent page | A record page (P.2) with tabs: Overview (what it does and for whom), Instructions, What it may do (Off, Ask first, Allowed), Activity. |
| AI.4 | What AI can do | The MCP tools page becomes **What AI can do**: actions in plain words, grouped by area, with how agents may use each. Tool names, toolsets and token counts appear only with Show technical details (A.3). |

Values set while drawing, open to change:
- The agents list shows "On its own" as counts of Allowed and Ask first actions. Tabs: My agents, Everyone's agents (admins).
- Presets show what each is for, three things it does, and what it needs (an app, or "Works with Whity alone").
- Instructions are a plain text box written as to a new colleague; "What it may read" lists pages and templates; tone and language are choices.
- Connect an AI app: three steps (app, what it may do, set up) with the app's own steps, Copy address, and a dashed waiting line; no filled button on the last step.
- What AI can do columns: Action, Area, Agents (can do it, proposes, suggests only, never), If it goes wrong.

## 2.9 Workspace, billing and settings (locked 2 Nov 2026)
The Settings area, a person's account, billing, the audit log, and the operators' Platform pages (A40–A53, U04). Decided 2 Nov 2026:

| # | Decision | Locked value |
| --- | --- | --- |
| W.1 | Settings | One Settings entry in the sidebar; each settings page has a grouped sub-nav beside it (Workspace, Sign-in and security, Email, Data, Advanced) and keeps its own address, as built. |
| W.2 | Operators | Install-wide pages (Tenants, Plans and pricing, Promotions, System, Errors, Notification delivery, and the install's email, storage, feature flags and languages) live in the sidebar's **Platform** group, shown only to the system tenant. Workspace admins never see them. Email, storage and feature flags are also listed in the Settings sub-nav's own Platform group for the system tenant (owner, 8 Dec 2026), so the page you're on is always in the sub-nav. |
| W.3 | Account | A person's own settings in tabs: Profile, Sign-in and security, Sessions and devices, Preferences (language, theme, **text size** Standard or Larger, Show technical details). |
| W.4 | Audit log | Sentences grouped by day ("Amro Saleh changed Ahmad Khalil's unit to Abdoun"), with filters for person, agent, area and date; raw details behind Show technical details. |

Values set while drawing, open to change:
- The settings sub-nav adds a Devices group (Licensed devices), which had no link in the built app.
- Tags and tag groups share one page. Translations shows coverage tiles and "Only missing Arabic" by default.
- Text size Larger is 17px, every size one step up.
- Prices and discounts are typed with MoneyInput in normal units with the currency's decimals; Promotions default to the workspace's currency (US dollars in designs).
- System refreshes every minute and says so. Errors lead with plain words; technical details on request.
- Platform settings: install-wide switches as sentences; Email, File storage, Languages and Error tracking as tabs.

## Whity mobile (version 3.0, coverage complete 8 November 2026)
The phone app, designed mobile first and for one-handed use. Decided one part at a time from 8 Nov 2026:

| # | Decision | Locked value |
| --- | --- | --- |
| M.1 | Scope | A do-on-the-go companion: everything people do away from a desk (approvals, inbox, agents, forms, documents to read and sign, stock counts, notifications). Setup, builders and admin stay on the web. |
| M.2 | Navigation | A bottom tab bar in the thumb zone: Home, Inbox, a centre **Create** button, Agents, More. Apps and settings live in More. |
| M.3 | Platform | One Whity look on iPhone and Android (Flutter), with native behaviour: system back gesture, share sheet, haptics, date pickers and keyboard. |
| M.4 | Main action | A sticky bar at the bottom, above the tab bar, holds the screen's one main button, full width; secondary actions sit beside it or in a sheet. The top of the screen is for reading. |
| M.5 | Size | Body text 17px, nothing below 14px; every tappable target at least 48 × 48. The app follows the phone's own text-size setting. |
| M.6 | Gestures | Customisable per person. By default, swipes only do safe things (mark read, archive, snooze), always with Undo, and approve and decline are buttons. Power users can opt in to swipe to approve and decline in their preferences. |
| M.7 | Search | On list screens the search bar sits at the bottom, above the tab bar; filters open as a bottom sheet. The title stays at the top. |
| M.8 | Security | Face or fingerprint to open the app after a while and to confirm tier-3 actions (instead of typing a name); a 6-digit app PIN as the fallback. |
| M.9 | Swipe limits | With swipe to approve turned on, a swipe approves only tier-1 and tier-2 items, with Undo. Security-sensitive or irreversible items (tier 3) always open and ask for Face or fingerprint. |
| M.10 | Home | Waiting for you shows one decision card at a time by default (next card after each decision); a list is a personal option. Tapping opens the full decision with Approve in the bottom bar. |
| M.11 | Create | The centre button opens a sheet: Ask an agent on top, then six large tiles chosen by role (Fill a form, Scan a receipt, Stock count, New note and others), which each person can change. |
| M.12 | Agents tab | Chat plus activity: talk to your agents (type, or hold to speak) and see what they did and proposed today in one feed. |
| M.13 | Themed by the installation | The app connects to a Whity installation, pulls its design tokens on connection, and styles itself accordingly, so custom installations get their own mobile app for free. |
| M.14 | Connecting | Email first: the person types their work email and the app finds their installation and workspace. Or they scan a QR code from the web app, or type the installation's address. |
| M.15 | Theme scope | The installation's full published tokens (colours, type, corners, logo, name, light and dark), with Whity defaults filling any gap. Guard rails: the 17px and 48px minimums (M.5) always hold, and a colour pair that fails contrast falls back to its Whity default. |
| M.16 | App identity | Free: the Whity app, fully branded inside once connected; its store icon and name stay Whity. Paid add-on: an installation's own app in the stores, with its icon and name, built from the same code. **Confirmed 21 Nov 2026 (BM.5, section 33 Q6, owner "Accept all"):** the own app in the stores stays paid, as a hosted service (BM.18). |
| M.17 | Switching | A person can add several installations and workspaces and switch between them; switching re-themes the whole app, and notifications say which workspace they come from. |
| M.18 | Onboarding | First-time mobile screens set up the person's preferences and show them around the app. |
| M.19 | Motion with meaning | Lottie animations enhance onboarding and key moments, and every animation follows resistance and animation principles so it tells the app's story and explains the interaction, never motion just to look good. |
| M.20 | Destructive swipes | Delete and other destructive swipes feel hard and resistant. |
| M.21 | Tier 3 swipes | Swiping a tier-3 card makes it feel stuck: it barely moves, then a popup says tier 3 needs verification and asks for it (Face or fingerprint, M.8). |
| M.22 | Onboarding contents | People may be new to Whity entirely, so onboarding also handles creating their Whity ID (and what comes with it), as well as the story, preferences and the guided tour. |
| M.23 | Lottie, two kinds | Brand animations make the Whity brand make sense (the story). Real UI in motion explains what each preference will mean for the person when they choose it. |
| M.24 | Destructive swipe feel | Heavy, with a point of no return: the row follows the thumb at about a third of its speed, the red grows, a firm haptic tick at 70%; let go before it and it springs back. Undo after. |
| M.25 | Reduce motion | When the phone asks for less motion: Lottie stops on its last frame, movement becomes fades, resistance stays as haptics and colour, and the tier-3 "stuck" becomes a short buzz and the popup. |
| M.26 | Whity ID | One account for every installation: sign in once with Whity ID and reach all your workspaces on any installation. Installations may also keep their own sign-in (Google, Microsoft, their SSO). |
| M.27 | Creating a Whity ID | A combination: email and password as the basic way; signing up with Google or Apple also creates a Whity ID; the phone's passkey is linked to the Whity ID as a trusted device, and from then on the person approves their sign-ins elsewhere from their phone (like Google's prompts). Authenticator apps can be set up too. |
| M.28 | Onboarding order | Story → Whity ID → workspace → preferences → guided tour. |
| M.29 | No workspace yet | Two cases. A **tenant creator** creates a tenant (workspace) on an installation: app.whity.dev or a custom deployment built with Whity. A **customer of a tenant** needs the least resistance possible to sign up and use that tenant's product, on Whity or on a custom installation. |
| M.30 | Tenant creator | Creates the essentials on the phone, then goes: choose the installation (app.whity.dev or a custom address), name, logo from a photo, main colour with a live preview, invite people, and plan and trial if the installation sells plans. The rest happens on the web, with a link emailed. |
| M.31 | Tenant's customer | Arrives by the tenant's link, website or a QR (on a receipt, say); the app opens already in the tenant's brand, and Continue with Apple or Google creates their Whity ID and joins them in one step. No story or tour unless they ask. |
| M.32 | Approving sign-ins | The phone asks "Is this you signing in?" with the place and device; the person taps the number shown on the other screen, then Face or fingerprint. |
| M.33 | Protecting the account | A "Protect your account" step in onboarding: save this phone as a passkey (the default), or set up an authenticator app; required only when the workspace demands two-step sign-in. |
| M.34 | Your picture | Onboarding helps people make their picture: a pattern generated from a random seed, or an uploaded profile photo. |
| M.35 | The patterns | Built from Whity's own shapes (the sheet with its offset, the dashed sheet, the platform), arranged by a seed from the person's Whity ID, so the same person always looks the same. |
| M.36 | Picking | The pattern made from their name, a Shuffle button, and a row of six alternatives to tap. |
| M.37 | Pattern colours | From the palette of the installation where the Whity ID was made, with contrast guard rails; the picture keeps those colours in every installation. |
| M.38 | Photo | Take a photo or choose one, with a round crop; the step comes right after confirming the email; the Google picture is offered first when they signed up with Google; skippable, keeping the pattern. |
| M.39 | Full app pages | Whity mobile gets its full set of pages: Inbox, More, preferences, sign-in and security, and management pages, with the states between them. |
| M.40 | Management on the phone | On-the-go essentials: approve, let people in, invite, pause or remove people, pause agents, see activity and billing, sign documents, fill forms, count stock. Deep setup (roles, route templates, form builder, branding, plugins) opens on the web, with a one-time link emailed and approved on the phone. |
| M.41 | More tab | The person's card on top (picture, name, role, workspace), the workspace switcher, then grouped 56px rows: My work, Manage (admins only), You (preferences, sign-in and security), Help and about. |
| M.42 | Sign-in and security | A status checklist on top ("Well protected, 3 of 4": strong password, this phone as a passkey, recovery codes, authenticator app) with the missing step as a button; then ways to sign in, devices, recent sign-ins, app lock, recovery. |
| M.43 | Inbox tab | **Owner decision (WHIT-1816), web and phone:** one list of everything waiting, whatever part it came from, **urgent first, then newest**. Four tabs (To do, Mentions, Updates, Done) and one filter, All types, beside them; never a second row of tabs. The app's one search field searches it, at the bottom on a phone (M.7). Each row says what to do in one word: Decide, Reply, Read, Fix or Open. Swipes as the person set them (M.6). **Each person can choose Newest first or Oldest first for To do** (owner, WHIT-2151), beside the filter; a workspace can start its people with Oldest first (Settings › General), and newest stays the default. Urgent stays on top in both. Oldest first counts a form from the day it was first sent, so changes or a move to another route cost nobody their place; the row says that date. A form's responses have the same choice. |
| M.44 | Push notifications | Notifications only open the app: no Approve or Decline on a notification. Opening asks for Face ID and lands on that decision. |
| M.45 | Arabic | Fully mirrored: tab order, back arrows, lists, sheets and swipe directions. Numbers, amounts and codes stay Western digits, left to right. |
| M.46 | Which hand | A preference, right hand by default, that moves the main button in two-button bars and steppers to the thumb's side and flips the swipe-to-approve direction. |
| M.47 | Tablets | Same app; from 744 points wide, lists and their detail show side by side and a side rail replaces the tab bar. |

Values set while drawing the picture step (open to change):
- The step is 3 of 5 in creating a Whity ID, before Protect your account; changed later from More › Profile › Picture with the same screens.
- Four pattern layouts (sheet on the platform, stacked sheets, dashed sheet with a dot, sheet on a diagonal band), a slight rotation, at most three shapes so each reads at 24px. Fixed lightness: pale background near the brand hue, the brand colour, its dark (the mark's offset colour), one accent hue.
- The preview is 168px; the six alternatives are 48px with 52px targets; Shuffle and Use a photo sit side by side in the lower half.
- The crop is a 300px circle on a dark screen; a zoom slider and a Turn button make it work with one thumb (pinch still works); "How it'll look" shows 48, 32 and 24px.
- Apple shares no picture, so Apple and email sign-ups start from their pattern. Customers who join a tenant with Google (M.31) get their Google picture without this step.
- Patterns are for people only: agents keep the robot, the system keeps the mark. Removing a photo goes back to the pattern.
- Components: `Avatar pattern=… hue=…`, `W.avatarPattern(seed, hue)` and `W.brandHue(hex)`; two icons added (shuffle, rotate), 123 in all.

Values set while drawing the full app pages (open to change):
- Inbox: Updates group by day and show Undo with the time left. The order and the filter are the owner's decision (M.43).
- More shows the Manage group only to people with admin rights. Help and about includes a help assistant (an agent), replay the tour, the story, reporting a problem with a screenshot and log.
- Preferences: Display, Using Whity, Feel (haptics, sounds, reduce motion), Data (Wi-Fi only downloads). Swipe left and right are each chosen from a list; swipe right to approve is off by default. Sign-in approvals can't be turned off; quiet hours default 22:00 to 07:00; the lock screen hides amounts by default.
- Security: app lock asks again after 5 minutes by default; three failed Face IDs fall back to the 6-digit PIN; tier-3 decisions always ask for Face ID. Authenticator setup on the same phone uses a direct link or a copyable key instead of a QR. Showing recovery codes asks for Face ID; ten codes.
- People: tabs Everyone, Want to join, Invited; search at the bottom with a + beside it to invite; pausing, resetting two-step and removing a person are tier 3 (Face ID). A request to join gets the Member role unless changed.
- Agents (managing): Pause all agents is the emergency stop; pausing one agent needs no Face ID, since it's safe and reversible; permissions change on the web.
- Documents: To sign first; signing is always Face ID; Return sends it back with a comment.
- Forms: one step per screen, saved as you go; stock count with a 72px stepper, + on the thumb side.
- Offline: tier-1 and tier-2 decisions queue and send later; signing and tier 3 wait for a connection.
- Links to the web work once, for 15 minutes, and the sign-in is approved on the phone.
- Fourteen icons added for these pages (key, archive, barcode, signature, at, fingerprint, shield, text-size, gesture, card, pause, play, attach, ban): 137 in all.

Values set while completing mobile coverage (open to change):
- In Arabic the main button follows the hand setting, not the reading direction: with the right hand (default) Approve stays on the right.
- Notifications name their workspace, hide amounts on the lock screen by default, stack per agent, and open on a press-and-hold with Open in Whity; in-app banners last 4 seconds and never cover the bottom bars.
- Unlocking: Face ID straight away, app PIN fallback, five wrong PINs sign the phone out. A new phone signs in by number matching on the old one or with a passkey; a lost phone uses a recovery code or the admin resets two-step.
- Tier-3 verification lasts 2 minutes. Decline asks for an optional reason and, by default, tells the agent. Editing an agent's draft shows how much changed.
- Receipt scanning marks each read field Sure or Check. Voice: hold to speak, let go to send, slide left to cancel. Unclear requests make the agent ask one question with tappable answers first.
- Search everything is reached by pulling down on Home or setting a list's scope to Everything; results group by kind; nothing found offers an agent.
- The customer app uses the tenant plugin's tabs; payments offer CliQ (default), card and cash on delivery.
- Largest text sizes stack rows and show the tab bar as icons, with labels on press and hold. Screen readers read a decision card as one sentence.
- Tablets: list pane 400 points; sheets become centred dialogs or popovers; actions sit at the bottom right of the detail.
- Sessions end after 30 days by default; an update can be required by the installation; no-access pages offer "Ask for access"; errors show a reference code.
- Section 26 lists the mobile screens as MB01–MB62.

## Work and operations (version 3.1, coverage complete 8 November 2026)

Decided from 8 November 2026. Sixteen areas: documents, flows, agents, agent chats, meetings, inventory, tasks, boards, organisational units, roles and delegations, approvals, approval gating, forms, applications, money and expenses, subscriptions and tiers, appointments.

| # | Decision | Choice |
| --- | --- | --- |
| X.1 | Surfaces | These sixteen areas are designed for web and mobile in full, including setup and builders on the phone. For them, this replaces M.40's "deep setup on the web". |
| X.2 | Boards | Kanban boards for work. |
| X.3 | Meetings | Both: everyday meetings, and formal meeting bodies (committees with members, terms, quorum, minutes and resolutions). |
| X.4 | Applications | Requests people submit (a permit, membership, a job, a grant), with review stages and a decision. |
| T.1 | Agents and tasks | Agents complete their tasks on their own when their scope allows; "Ask first" actions still become proposals. |
| T.2 | Boards and tasks | A board is a view of tasks: each board is a project, columns are task statuses, and the same task shows in lists, calendars and boards. |
| T.3 | Taskaat | Tasks integrate with Taskaat (taskaat.dev), which is the engine: tasks, boards, checks, evidence and decisions live in Taskaat; Whity's Tasks and Boards pages read and write them with Whity's people, permissions, approvals and look. Whity works with Taskaat on the integration. |
| T.4 | Done when | Agents' tasks must have a "done when" check written before work starts, and submit evidence for a person to accept; people may add a check when it helps. A task closed without passing evidence stays "Done, unverified". |
| MT.1 | Minutes | An agent drafts minutes, resolutions and action items from typed notes and an optional recording (everyone told); the secretary approves, the chair signs. |
| AP.1 | Appointments | Customers and staff both book: customers on the tenant's booking page or in the customer app; staff manage calendars of people and rooms, services and availability. |
| IN.1 | Inventory | Stock in every place (counts, transfers, reorder levels, the Stock assistant proposing reorders), plus recipes (what goes into what you make, and its cost) and batches with expiry dates. |
| MO.1 | Money and expenses | All of accounting in core. Core: a double-entry ledger, the chart of accounts, journals, invoices and bills, payments, the sales tax return and SDK hooks, plus expense claims and petty cash (Q5 of section 32; company cards later); multi-currency, fixed assets, budgets and consolidation follow in core; JoFotara and live bank feeds are paid integration plugins. Companies with an accountant's system export to it. **Changed 21 Nov 2026 (section 32), owner:** "Core basics, paid plugin", then the same day "All into core"; tax "Jordan first". |
| SU.1 | Subscriptions and tiers | Both: the workspace's own Whity plan (Billing), and plans a tenant sells its customers, in tiers, with subscribers, renewals and failed payments. |
| AA.1 | Applications review | Each application type has a form, stages and scoring criteria; reviewers score against the criteria; an agent checks documents first and asks for what's missing. |
| CH.1 | Chat | Agents' chats and people's chats share one chat: agents are part of the team, join direct chats and groups, and are clearly marked (robot face, an Agent tag, who they work for, what they may do in that chat). |
| CH.2 | Chat members | One-to-one by default; any chat can add people and several agents, who hand work to each other in the open. Adding an agent says what it can read (from now on by default), who it works for there, and what it may do. |
| AQ.1 | Approvals in bulk | Reviewing one at a time stays the default; a list view lets ordinary tier-1 items be approved together; tier 2 and 3 always open one by one. |
| AG.1 | Approval gating | Every gating approval asks for Face ID or a passkey; clearing someone's two-step also needs a second admin, who can't be the requester. |
| FL.1 | Flows | Workflows across everything: a trigger, steps where people decide and agents act, conditions and waits. A document's route is one kind of flow. |
| FL.2 | Building on the phone | Flows and forms are built on the phone as a list of steps in sentences, no canvas; a step can be added between any two. |
| OR.1 | Organisation on the phone | Browse units level by level, change someone's role, and hand your decisions to someone while you're away ("I'm away"), with dates. |
| DC.1 | Documents on the phone | Read and sign, comment and suggest, edit text and checklists; tables, fields and templates show and take comments, with editing on the web; an agent helps with text. |

Values set while drawing round 1 (open to change):
- Sidebar: a **Work** group (Tasks, Boards, Meetings, Appointments, Applications) after the top items, and **Operations** (Inventory, Money and expenses); Agent chats joins AI.
- Tasks: tabs My tasks, Assigned by me, Agents' tasks, All; groups Overdue, Today, This week, Later, Done today; List, Board or Calendar. The task panel: Done when (blue box), evidence item by item, the gate (Send back, Accept as done), decisions, and the Taskaat task and sync time. "Open in Taskaat" opens the same task.
- Boards: columns To do, Doing, Awaiting review, Done by default; **Awaiting review is the gate** and can't be skipped by dragging (skipping marks the task unverified). Dragged cards lift onto the plane, tilted 2°.
- Meetings: formal meetings have a blue edge; bodies list chair, secretary, members, schedule and quorum. Resolutions are numbered per meeting (14/1) with votes. Action items become Taskaat tasks when the minutes are approved; agents' items get a drafted done-when check. Recordings are kept 30 days by default.
- Appointments: day and week views with people and rooms as columns; booked blue, checked in green, requests dashed amber; reminders by WhatsApp 24 hours and 2 hours before; cancel or move up to 24 hours before by default.
- Nine icons added (kanban, meeting, appointment, flag, video, record, gavel, evidence, check-in): 146 in all.

Values set while drawing round 2 (open to change):
- Sidebar: Operations holds Inventory, Money and expenses, and Subscriptions.
- Inventory: tabs Stock, Batches, Recipes, Counts, Transfers; a low figure is red; expiring within 7 days is flagged; first expiring, first out. Making a batch takes the ingredients out, adds the product with a batch number and expiry (made date + shelf life), and prints labels; a shortage says what to do.
- Money: tabs Overview, Expenses, Invoices, Payments, Budgets, Accounts, Sales tax. Account names are plain words with the codes beside them. The Bookkeeping assistant sorts bank lines into accounts; matched lines can be posted together, guesses need a choice. The sales tax return is for two-month periods with JoFotara reporting counts; Whity prepares it, the company files it. Over budget changes who approves (here, the owner).
- Subscriptions: retries 3 times over 7 days, a WhatsApp each time with a link to pay, then pause (not cancel); CliQ and card. "Chosen most" comes from real numbers. Cancelling asks once whether to pause instead.
- Applications: others' scores stay hidden until a reviewer saves their own; the average shows once two have scored. Stages in a pipeline with counts; bulk moves with a message template per stage.
- Six icons added (package, transfer, recipe, batch, bank, wallet): 152 in all.

Values set while drawing round 3 (open to change):
- **CH.3, the phone's fourth tab becomes Chat** (it was Agents, M.2 and M.12): people and agents together, with Agents today as its second view. Arabic: المحادثات. Reverse this if the Agents tab should stay.
- The sidebar gets **Chat** among the top items (with an unread count); the AI group keeps Agents, Connected AI apps and What AI can do.
- In chat, agents' messages have a blue edge (web) or a blue-tinted bubble (phone); proposals are dashed cards showing who must decide, and only that person sees Approve; hand-offs and "is drafting" are system lines. Agents read a chat only from when they joined (unless set otherwise, which everyone sees) and never other chats.
- Approvals list: kinds are named Ordinary (tier 1), Check first (tier 2) and Needs verifying (tier 3, with a lock); bulk approval keeps a separate Undo for each item.
- Gating shows request dates and the identity checks done (who called whom, when).
- Agents can be created on the phone in four steps: preset, instructions, what it may do, where it works.

Values set while drawing round 4 (open to change):
- Sidebar: **Flows** joins the Work group; Route templates move into Flows (a document still shows its route on its Routing tab).
- Each flow reads as a sentence with its changeable words highlighted. Kinds of step: trigger (blue), condition (amber, Yes and No side by side), a person decides (a person, a role, a unit's manager), an agent acts (dashed), wait, done. "Describe a flow" lets an agent draft one. Publishing a new version applies to new runs; runs in progress finish on their version. If no one answers: remind after a day, then pass it on after two (per step).
- I'm away: dates, a delegate, what goes to them (approvals in flows, agents' proposals, documents to sign); anything above what the delegate may approve waits; a message for people who write; coming back early ends it.
- Role changes on the phone describe each role in plain words; more powerful roles ask for Face ID; the permissions grid stays on the web.
- Suggesting on the phone shows a green "Suggesting" chip; deletions red and struck, additions green and underlined; the document's owner accepts or rejects; an agent's text help arrives as suggestions.
- Four icons added (trigger, branch, away, org): 156 in all.
- All sixteen areas now have web and phone designs (coverage table in section 27).

## Roadmap (8 November 2026)

| # | Decision | Choice |
| --- | --- | --- |
| R.1 | Near term | The low-hanging fruit joins the plan. Design next: contacts, custom fields on existing records, spreadsheet import, receiving goods and supplier bills, waste and stock adjustments, bank reconciliation, basic reports, the 80 mm receipt, agent notifications by email and WhatsApp. Build after A6: A7 quick wins on built pages, A8 contacts and import, A9 custom fields, A10 tasks and boards on Taskaat. |
| R.2 | Long term | Everything else goes to the long-term plan, in order: Studio (custom records, views, formulas, page builder), the flows engine with code steps, sales and point of sale, full inventory and production, accounting's later core phases (multi-currency, fixed assets, budgets, consolidation; accounting moved forward to section 32, owner 21 Nov 2026: "All into core"), HR and payroll, projects with time tracking, building the 3.1 modules, Whity mobile, reporting, integrations, platform (several companies and currencies, test and live, packaging customizations), live collaboration. Section 28. |

## Near-term pages (version 3.2, 8 November 2026)

The roadmap's near-term design items N1–N9 (R.1) are drawn. Values set while drawing (open to change):
- Sidebar: Operations holds Contacts, Inventory, Money and expenses, Subscriptions and Reports.
- Contacts: one record for customers and suppliers (a contact can be both); balances in mono, late red; a contact's page shows the workspace's own fields.
- Custom fields: twelve kinds (short and long text, choose one or several, amount, date, time range, a person, a contact, yes or no, file, formula); usable at once in lists, filters, document merge fields and flow conditions.
- Import: Excel or CSV; Whity suggests matches and fixes what it can (adds +962), says what will be created, updated and skipped before anything changes, and the whole import can be undone for 24 hours.
- Receiving and bills: three-way match (ordered, received, billed) line by line; the Bookkeeping assistant reads the bill and proposes the fix for a mismatch.
- Waste: reasons from a short list; approval above $25 a line by the branch manager; end-of-day reminder at closing time.
- Bank reconciliation: statements uploaded or forwarded; exact matches confirmed together; the assistant's likely matches dashed; the month closes at a zero difference.
- Reports: profit and loss against the previous period, who owes us and whom we owe by 0, 1–30, 31–60 and 60+ days, balance sheet, stock value, sales tax; PDF and a monthly email.
- The 80 mm receipt: 72 mm printable, Geist Mono, sales tax 16%, the currency's decimals ($ with 2 in designs), the JoFotara QR, Arabic mirrored with Western digits.
- Agent notifications by email and WhatsApp only open Whity, like push (M.44); at most one per agent per hour except sign-in approvals.

## Websites (8 November 2026)

| # | Decision | Choice |
| --- | --- | --- |
| WS.1 | whity.dev | Two doors, companies first: the page speaks to small companies (what Whity does, agents, made for here, your brand, plans in US dollars), with a second door to builders (open source, SDK, MCP) |
| WS.2 | Deliverable | Each site as design-system cards plus build-ready static pages: whity.dev, brand.whity.dev, health.whity.dev, id.whity.dev (sign in, approve on the phone, account), docs.whity.dev (home and an article). Section 29 |
| WS.3 | Languages | English and Arabic, fully mirrored under `/ar/`; the name stays "Whity" in Latin letters |
| WS.4 | People in the designs | The Whity team stands in for every person in cards, pages and docs: Amro Saleh, Awss Haddad, Ahmad Khalil, Ibrahim Mansour, Emad Nasser (Arabic: عمرو صالح، أوس حداد، أحمد خليل، إبراهيم منصور، عماد ناصر). Where a screen needs more than five people, a team first name takes another common surname. Companies stay fictional (Example Bakery and friends) |
| WS.5 | Plans on whity.dev | Prices, limits and features are read from Whity's backend (`GET /api/public/plans`, built from the entitlement bundles of ADR 0010), with fallback to the copy last saved in the visitor's browser, then to the plans built into the page. Contract in section 29 |
| WS.6 | whity.dev hero | Headline kept ("Your company's work, in one place. Agents prepare it. You approve it."); the picture is the web Home with the phone in front, both showing what's waiting for approval; Book a demo opens Whity's own booking page |
| WS.7 | What it does, and module pages | The home section leads with four large cards (invoices and money, stock and recipes, approvals, documents and signing), each with a small screen and a link to its page; the other four sit in a compact row. Each of the four gets its own page from one template (hero with a screen, what you can do, agents, works with, questions, final call), in English and Arabic |
| WS.8 | whity.dev Agents | One proposal visitors try themselves: Approve sets it down on the plane, Undo plays it back, and the three steps light up as it goes; then an "Agents never" list (do more than you allow, have more rights than their person, hide what they did, pass for a person). "Your name on it" lets visitors try a colour on the brand animation; each module page has its own animation |
| WS.9 | whity.dev Made for here | Five points (Arabic and English, JoFotara, CliQ, WhatsApp, any currency with its own decimals, dinars to three included), each with a small animation, beside a receipt visitors switch between English and Arabic: the layout mirrors, the numbers don't change |
| WS.10 | Small details on the sites | The hero sets down once on load (the web Home lands on its plane, then the phone slides in); approving on the hero's phone updates the web Home behind it, with Undo; sections ease in once (10 px, 400 ms); the main button lifts and its plane grows on hover; clickable cards lift onto the plane; the nav gets a line once the page scrolls. None of it runs when less motion is asked for, and every page works without it |
| WS.11 | whity.dev For builders | A terminal types the real install commands from whity.dev/install once when seen, with Copy and Play again; three cards (open source, build apps, agents can run it) with small animations; one line for agencies ("sell Whity under your own brand") linking to a partners page to design later. The terminal stays left to right in Arabic |
| WS.12 | whity.dev Questions, final call, footer | Eight straight answers, always open (free, growing past 5, agents, where data is kept, leaving, Arabic, developers, who approves), then "Book 30 minutes with the team"; the final call sits on its own sheet on the plane with four ticks (free for 5, no card, Arabic and English, leave with your data); the footer shows live status from health.whity.dev (a plain link if it doesn't answer), the four promises and Back to top |
| WS.13 | whity.dev Security page | One page at `whity.dev/security` (Arabic under `/ar/`): a plain promise and a lock that sets down on view; six areas done properly (signing in, who can see what, agents, risky steps need two people, your data, open to inspection), three ticks each; "What we don't have yet" says plainly there are no certifications or outside audits so far; reporting is by email to security@whity.dev and `/.well-known/security.txt`, four steps, and credit by name (no money for now) in a "Thank you" list that starts empty; hosting is not named yet |
| WS.14 | Mega footer on every whity.dev page | A deep-blue blueprint band: the logo, one line on what Whity is, live status, language and a colour switch (same as my device, light, dark; remembered on that browser); "Talk to the team" with Amman's time and Book a call; all eight things Whity does as white tiles that set down one by one onto a long plane when they come into view; five link columns (Product, Company, Builders, Trust, Your account); a giant faint "Whity" that rises letter by letter onto a dark plane; the legal line, the four promises and Back to top. A soft light follows the mouse. Nothing moves when less motion is asked for, and it all works without scripts |
| WS.15 | whity.dev Partners page | One page at `whity.dev/partners` for four kinds of partner: agencies selling Whity as their own, companies setting it up for clients, plugin developers, and hosts running it for regulated clients. Visitors type their agency's name and pick a colour to see the sign-in page their clients would get (`id.youragency.jo`, no Whity name anywhere). Terms are contact-based for now: no prices, discounts or shares on the page; a call (`app.whity.dev/book/whity/partners`) agrees them partner by partner. "None yet. We're looking for the first." with empty slots. Four straight answers and a final Book a call. This supersedes showing the BM.10 partner price and revenue share publicly until they're set |
| WS.16 | whity.dev About page | One page at `whity.dev/about`: the story is repeated client work ("We kept building the same system. So we built it once, and opened it."), shown as three client copies of the same system that slide together into one base on the plane when the page opens. Facts: started 2026, made in Amman, Jordan (no street address), open source, Arabic and English. The four promises. A short note from the founder, signed Amro K. Saleh, Founder (Whity has one founder; initials, no photo). No registered company name yet, so none is shown. The site keeps saying "the team" |
| WS.17 | Global, not Jordan-only | Whity is a global tool. Marketing never says it is built for companies in Jordan or the region. Hero eyebrow "For small and growing companies"; "Made for here" becomes "Works locally: Local where it matters" (your tax system's e-invoicing with Jordan's JoFotara first, local payments like CliQ in Jordan, your currency to the right decimals); prices are "published, monthly" with no currency named in copy (the plans feed sets the currency); data is kept "in a region your country's data protection law accepts, with an in-country option"; footer: "Open source, for companies anywhere". Jordan stays only as the origin (built in Amman, Amman time for calls) and as examples. Updates the wording of WS.1, WS.9, WS.13, WS.15, WS.16 and how BM.9 is described publicly; BM.9 itself (which regions are offered) is to be re-checked for a global offer |
| WS.18 | Hosted in the EU | Whity's own hosting is in the EU: servers and database on EU servers (the provider is not named), files on Cloudflare R2 (EU), backups on Cloudflare (EU); domains and connections go through Cloudflare's worldwide network, which stores nothing of the customer's. The sites say "Hosted in the EU" (a footer badge linking to the Security page) and "stored in the EU"; no GDPR claim until a lawyer checks it. The Security page lists the providers (what, who, where), as is standard. Data inside one country: we host a dedicated installation there for a fee, or the company runs Whity on its own servers, with no plan limits, and pays only for the paid plugins it uses (BM.3, owner 2026-11-17). Replaces the Jordan-region wording of BM.9 and lifts WS.13's "hosting is not named yet" |
| WS.19 | whity.dev Contact page | One page at `whity.dev/contact`. "Talk to us." with Amman's time, and a "Who are you?" card that sends people the right way: new to Whity (book a call, write a message, hello@), my company uses Whity (Help inside Whity, the guides, support@), I run Whity Core myself (GitHub issues, docs, install), agency or host (partners call, Partners page, partners@). A message form (topic chips, name, optional company, email or phone, message) posts to `app.whity.dev/api/public/contact`; if sending fails the message stays and hello@ is offered. Four addresses with copy buttons: hello@, support@, partners@, security@. No promise on reply time ("We read everything") |
| LT.4 | Lottie in the app | The web app and the phone use Lottie at five kinds of moment: empty states, done moments, the first run, waiting, and errors (14 new files, 31 in all). Approving **one** item plays `approve-set-down` (1.2 s) and Undo plays it back; **bulk** approval stays the 200 ms set-down in code (5.4 now covers bulk only). Lively but short: everyday moments 1–1.5 s, first-time and rare ones up to 3 s; empty states once a session per list, first-run scenes once ever; loops only while really waiting. One scene at most on a screen, never blocking, and the words always say what happened. New **Animations** setting (Full, Calm, Off; reduce motion means Off). Cards `TplMoments`, `TmMoments` |
| WS.20 | Install in one line | `curl -fsSL https://whity.dev/install.sh \| sh` (the team writes the script, spec in section 29): checks Docker and Node.js and stops with plain words if one is missing, downloads Whity Core into `./whity-core`, starts PostgreSQL 15 and the app in Docker, sets up the database with sample data (`--empty` for none), prints an admin sign-in with a one-time password, opens localhost:3000; options `--dir`, `--empty`, `--version`. `whity.dev/install` shows the line, the five steps, the manual README steps (no local PHP: `make setup`; the old `composer install` step was wrong) and where next. The home page's builders terminal now shows the one line |
| WS.21 | Privacy page | `whity.dev/privacy`: privacy in plain words (what we keep, why, where: the EU, who can see it, how long, what you can do), the other questions (your customers and staff, cookies: only sign-in and language, agents, changes), and a marked place for the full policy once a lawyer has checked it. Retention numbers in brackets until decided |
| WS.22 | Licence page | `whity.dev/license`: AGPL-3.0 with the Whity Plugin Exception in plain words (you can, you must, the plugin exception), a "Can I…?" table of common cases, the name ("The code is free; the name is not"), and links to LICENSE on GitHub and gnu.org rather than a copy. Marked as a guide, not legal advice |
| WS.23 | whity.dev 404 | The not-found animation, "This page isn't here.", and five ways on: Home, What it does, Plans, Docs, Contact |
| EM.1 | Emails | Fifteen emails in English and Arabic, build-ready in `handoff/emails/` with placeholders: account (invitation, verify email, reset password, new sign-in, two-step turned off), money to a workspace's customers (invoice, quote, payment reminder, receipt), agents (needs your approval, which only opens the app; daily summary at 18:00), workspace and billing (workspace ready; from Whity itself: plan limit, payment failed, Whity receipt). White-label: the workspace's logo, name and colour, "Sent with Whity" removed with white-label. Body 17 px, one main button, dark mode supported. Security emails can't be turned off |

The build plan gains A11 (receiving, waste and bank), A12 (reports and agent notifications) and W1–W5 (the websites, in the order whity.dev, health, id, brand, docs).

## Business model and positioning (8 November 2026)

Approved by the owner on 9 November 2026, for now; trusted reviewers have the one-page summary (English and Arabic) and their feedback may change the numbers.

| # | Decision | Choice |
| --- | --- | --- |
| BM.1 | Positioning | Company-first: "Your company's work in one place. Agents prepare it, you approve it." Builders and agencies come second: "Run it, or sell it as your own." Matches WS.1 |
| BM.2 | Three ways to run Whity | **Whity Cloud** (app.whity.dev, shared): the free way in, with Whity's own apps only, no third-party plugins or custom code. **Dedicated hosting**: we host a company's own installation and the company manages its Whity; needed for plugins and custom code, because plugins need a dedicated installation. **Own server**: Whity Core, free and open source |
| BM.3 | Free limits | The Free, Team and Business plans and their limits are only for Whity's hosted service, Whity Cloud (app.whity.dev). There, Free is up to **2 staff accounts** and **100 customers a month** (owner 2026-11-17). Agents and customers don't count as staff. A customer is someone outside the company who signs in with Whity ID, books, uses the customer app or portal, or pays online; contacts stored in records are always unlimited. A self-hosted installation of Whity Core has no plan limits of any kind, including on Whity's services (Whity ID, Whity Render, the mobile app, agents); what it pays for is paid plugins, licensed through Whity ID, and nothing else (owner 2026-11-17). **Changed 21 Nov 2026 (BM.17):** the limits become meters for seats and volume (staff, storage, records, messages, API and agent usage), still warn-only; Whity's paid plugins are now only integration plugins (BM.16). **Free base, owner 21 Nov 2026 (Q5, "Accept, all warn"):** 3 staff, 200 customers a month, 500 items, 100 invoices a month, 2 GB storage, 500 messages a month, 300 agent runs a month and 10,000 API and MCP calls a month, all warn-only; seat blocking on app.whity.dev goes back to warn. Contacts stay unlimited; customers a month, items and invoices are the counted records, storage covers the rest (Q4). Every workspace gets this free base, and the cap of 3 owned workspaces on app.whity.dev stays as abuse protection (Q9). **Self-hosted, confirmed (Q14):** no plan limits; it pays only for the integration plugins and hosted services it uses |
| BM.4 | Paid steps | Plans with clear limits on Whity Cloud: Free (2 people, 100 customers; owner 2026-11-17), Team (25 people, 5,000 customers), Business (100 people, 25,000 customers), then a quote. Extra people or customers come in packs. These numbers are the starting point to test with first customers; plan names and prices stay `[plan name]` and `[price]`. Agent work stays base plus usage. **Changed 21 Nov 2026 (BM.17), owner:** "Seats and volume": plans differ only in seats and volume, never in features; **past the base (Q7, owner "Accept all"):** an owner buys packs per meter; until then the warning stays; never a lock-out or deletion (BM.11) **Plan levels, owner 23 Nov 2026 ("Approve as proposed"):** Team USD 69 a month or 690 a year, Business USD 199 or 1,990 a year, Enterprise USD 1,000 a month (largest organisations, everything unlimited plus own domain, email sender, app and SSO). Team / Business: 25 / 100 staff, 5,000 / 25,000 customers a month, 5,000 / 25,000 items, 1,000 / 5,000 invoices a month, 25 / 100 GB storage, 5,000 / 25,000 messages a month, 3,000 / 15,000 agent runs a month, 100,000 / 500,000 API and MCP calls a month; all warn-only. Whity is sold in the instance's currency (USD), never the workspace's own (WHIT-1381) |
| BM.5 | White-label, what's paid | A workspace's logo and colour are free on every plan. Paid: its own web address, sign-in page and email sender, removing "Built on Whity", and its own app in the stores (M.16). **Changed 21 Nov 2026 (BM.14, section 33 Q6, owner "Accept all"):** the sign-in page and removing "Built on Whity" are free on every plan; the own web address and email sender are priced as part of Whity Cloud (they use Whity's certificates and mail reputation); the own app in the stores stays a paid hosted service (M.16, BM.18) |
| BM.6 | White-label, how far | Every Whity service is white-labelled on every level, including domain masking: sign-in (id.examplebakery.jo), documents and their QR check links, emails, notifications and the customer app run under the company's own domains, and Whity's name never shows to its customers |
| BM.7 | Hosting fee | A dedicated installation is a flat monthly fee by size (small, medium, large: `[price]`), plus Whity services above the free limits |
| BM.8 | Who hosts the services | Whity is the only host of Whity ID and Whity Render by default, for every installation; a self-hosted installation has no limits on them (BM.3, owner 2026-11-17). The exception is a paid on-premises licence (minimum contract, usage reported back) for regulated companies (banks, clinics, government) and large partners. Self-hosted installations keep working for a while if Whity ID can't be reached (open sessions continue; a local owner sign-in for emergencies). Core keeps supporting standard sign-in (OIDC), so Whity ID wins on convenience, not lock-in |
| BM.9 | Data region | Hosted services run in a region Jordan's data protection law (No. 24 of 2023) accepts for transfers, to be confirmed by a Jordanian lawyer; a Jordan-only setup is offered at a higher price for regulated companies |
| BM.10 | Partners | Agencies resell Whity to their clients under their own brand and choose how: a **partner price** (`[n]`% off; they invoice their clients; full white-label including domains) or a **revenue share** (clients pay Whity; the agency gets `[n]`% every month) |
| BM.11 | Promises | Published on whity.dev and in the docs: **Open stays open** (Core stays open source for good; nothing free moves behind a paywall); **Your data is yours** (export everything any time in open formats; leaving costs nothing; Core works with any standard sign-in provider); **Free means free** (the full product, not a trial, no card; passing a limit warns first and never locks out or deletes); **Plain pricing** (published prices in US dollars, monthly for small companies, no hidden fees; charges for hosting, services, white-label and support). **Changed 21 Nov 2026 (BM.13):** Plain pricing charges for seats and volume, integration plugins, hosting and hosted services, and support; white-label follows section 33 Q6 |
| BM.12 | Who owns sign-in | Core keeps its own password reset and two-step sign-in, so a self-hosted Whity works without Whity ID (BM.8). On Whity Cloud (app.whity.dev), Whity ID owns sign-in, and password sign-in there has been off since 2026-11-17 (WHIT-1168). Owner 2026-11-18, part of the 0.2.30 scope (#1938) |

Open: prices, the partner discount and share, pack sizes, the agent work included in each plan, the hosting sizes; since 21 Nov 2026 the Free base is set (BM.3), and since 23 Nov 2026 the paid plans' levels (BM.4). Core is AGPL, so others may host Core commercially; the closed services, the partner programme and the trademark (section 11) are what only Whity sells.

### Everything in core, pay for seats, volume and outside services (decided 21 November 2026)

Decided 21 November 2026: everything a business needs is in core; extra usage and users are paid, and so are plugins that integrate outside services such as payment gateways and tax-authority e-invoicing. Studio, Front Office and the accounting extras move into core; usage is charged as seats and volume; the register changes first, then the lanes. This replaces the split where what any team uses was core and what a business needs to trade was paid apps (Front Office, the paid accounting plugin, Whity Studio, paid industry plugins). The plan and the open questions are section 33 (`33-business-model.md`, WHIT-1319).

| # | Decision | Choice |
| --- | --- | --- |
| BM.13 | The model | Everything a business needs runs in Whity Core, free, on every plan and on a self-hosted install. Three things are paid: seats and volume on Whity Cloud (BM.17), plugins that connect outside services (BM.16), and hosted Whity services (BM.18). **Owner:** "everything is in whity... extra usage and users is what is paid, and outside integration plugins are paid" |
| BM.14 | Placing a new feature | Core by default. A feature is paid only if it is usage (a counted volume: seats, storage, records, messages, API and agent calls; the feature stays free and only the volume past the base is paid), if it talks to an outside service on the workspace's behalf (a paid integration plugin, with the extension point and a manual path in core), or if it is a hosted Whity service. Never paid for being advanced, for one industry, for being new or a "pro" version. When unsure, core. Worked examples in section 33 §2 |
| BM.15 | Into core | Whity Studio (theme editor, custom records, views, formulas, page builder), Front Office (stock, purchasing, bank, ledger and reports, invoices, quotes, receipts, trading emails, import) and accounting's multi-currency, fixed assets, budgets and consolidation become free core features. Front Office's parts move into the inventory and accounting lanes (IV.\*, AC.\*), plus quotes, the 80 mm receipt, trading emails and import; the theme editor into section 30. Whity Builder becomes Studio's editor in core after Front Office moves in, its AI authoring as core agent tools counted by the agent and API meters, and builder.whity.dev and the connector retire (owner, Q1, "Into core"). Salons' walk-ins, commission, price list and onboarding become core; a chair is a staff seat (Q3). Order in section 33 §6. **Owner:** "All into core" |
| BM.16 | Paid integration plugins | Whity Pay (the installer's Stripe, Polar or Paddle), JoFotara and other countries' e-invoicing, live bank feeds, WhatsApp, SMS, calendar sync and deposits. Core keeps the extension point and a manual path for each (mark paid, statement import, email and in-app messages, the core calendar), so nothing in core needs a paid plugin to work. Exchange rates: core fetches from one free public source; paid rate sources are plugins (Q11). Sold through the store and licensed through Whity ID; prices `[price]`. **Owner:** "outside integration plugins are paid like payment gateways, jofotara, etc" |
| BM.17 | Seats and volume | Paid plans charge for more staff, storage, records (customers, items, invoices), messages and API or agent usage, and differ in nothing else. Free keeps a generous base. Every limit only warns (SC.14) until paid plans charge for it; the places that refuse today (document renders by default, seats where `seats.enforcement` is `block`) change to warn. Core keeps a durable usage history per workspace and period to bill from (section 33 §5). The Free base is in BM.3 (Q5). Agent usage counts runs and tool calls; model tokens only when Whity supplies the model; bring-your-own AI counts as API calls (Q8). **Owner:** "Seats and volume"; Q5 "Accept, all warn". **What is counted (WHIT-1325, 21 Nov 2026):** API calls are MCP tool calls from people (their own AI) plus any outside caller that is not one of Whity's own apps; the web, phone and desktop apps are never counted. An agent run is one agent's work inside a 30-minute window from its first call, with its tool calls kept beside it. Tokens stay 0 until Whity supplies a model |
| BM.18 | Hosted services | Whity ID, hosted Whity Render, Whity Cloud, dedicated hosting (BM.7) and the on-premises licence (BM.8) keep their own pricing; they are services, not plugins |
| BM.19 | Retired | The Front Office add-on (USD 29 a month per workspace, included in Business, 14-day trial, 7 days' grace then read-only; owner 16 Nov 2026, WHIT-1131), the paid accounting plugin (MO.1 and AC.1 before this), Whity Studio as a paid product (TH.14 before this) and paid industry plugins (Salons per chair, Q3). **Owner, 21 Nov 2026 (Q2, Q12, "Yes, now"):** Front Office and Salons are free for every workspace on app.whity.dev from that day and the `plugin.front-office.*` price rows are archived; workspaces that bought or started a trial keep everything; "Front Office" is retired as a product name and its parts are named as features (quotes, invoices, receipts, stock). The per-workspace plugin switch, `PluginAccessInterface`, trials, grace and read-only stay in the SDK for integration and third-party plugins |
| BM.20 | Rollout | This register change first, then lanes: the accounting lane (section 32, AC.\*) and the theme lane (section 30, TH.15 onwards) adjust their own rows; Front Office, meters, integration plugins, Salons and Studio follow in section 33's order. **Owner:** "Register PR, then lanes" |

## Lottie (9 November 2026)

| # | Decision | Choice |
| --- | --- | --- |
| LT.1 | Where | The website and the app together: whity.dev (Agents, Your name on it, the module pages), the phone app's onboarding story, and empty and loading states. Inside the product, approving stays the 200 ms set-down in code (5.4) |
| LT.2 | How people interact | Try it yourself: people press Approve and Undo and watch it happen; other animations play once when seen and replay on a click or tap; nothing loops forever except real loading; less motion shows the last frame |
| LT.3 | How they're made | Real Lottie files written in code from the brand's shapes, with no text inside and every colour named after a token, so players recolour them for dark mode and each workspace's colour; editable in LottieFiles or After Effects, and a motion designer can polish them later |

## The web app on a phone (version 3.4, 13 November 2026)

Answers WHIT-1006. Applies to the web app under 640px wide, in the browser and installed (PWA). It reuses the phone app's parts (section 26) so the two look the same. Cards: `PwNav`, `PwLists`, `PwLibrary`, `PwEditor`, `PwCalendar`, `PwSettings`, `PwBuilders`, `PwShortSidebar`; each in English and Arabic, light and dark.

| # | Decision | Choice |
| --- | --- | --- |
| PW.1 | Navigation | **Owner decision:** the bottom tab bar on phones, in the browser as well as installed: Home, Inbox, the centre Create button, Chat, More (M.2, CH.3). Counts on Inbox and Chat. 640–767px keeps the top bar and drawer (`AppShellMobile`); 768–1023px the rail |
| PW.2 | More and Create | More lists everything the sidebar has, in the same groups and order, the account first, Settings and Help last. Create opens the phone app's sheet (M.11) |
| PW.3 | Keyboard | While the keyboard is open the tab bar hides and the screen's main button rides on the keyboard. In the browser our bar sits above the browser's own bar, padded for the safe area |
| PW.4 | Lists | Every data table becomes stacked rows: the title with status and a row menu, then who it is with and its amount together on one line without labels, then up to three label and value lines. A line that says nothing (empty, or nothing or everything done) is left out (WHIT-1815). Search with Filter and the main button sit at the bottom (M.4, M.7); Sort is a button by the title with the current order written under it; sort and filters open as sheets. **Select** shows boxes; the bulk bar takes the tab bar's place (main action, Export, More); Clear all / Choose all in the header, and a line offers every match when the screen is all chosen. Active filters are chips with ✕; nothing found offers Clear filters |
| PW.5 | Document library | A Folder button above the list says where you are and opens the folders as a sheet (unit filter, then the tree). Collections are in that sheet, Starred first (WHIT-1815: no strip of chips to swipe). List or grid by the title; sort beside the folder button; search at the bottom, results split into "In the title" and "In the text" |
| PW.6 | Editor | A full-screen task with no tab bar. Two short lines on top: Back, the title and Publish; then the mode button and the save state. The mode opens a sheet (Editing, Suggesting, Viewing); Suggesting tints amber. The toolbar docks at the bottom and rides on the keyboard: text style, bold, italic, list, insert, comment, More, hide keyboard. More tools is a sheet (Preview, Page view, PDF, Find, Version history, then insert tiles). Publish opens the check as a sheet and waits for required items. Viewing shows Comment, PDF and Share at the bottom |
| PW.7 | Calendar | Day is the phone agenda; Week is a list of day cards; Month is a grid of counts with the chosen day's bookings under it. The range on its own line between ‹ and ›, Today by the title, who and where as chips, three bookings then "n more" when busy, the weekend shaded. Services, Rooms and branches, Hours and time off and Settings switch from the title, as a sheet |
| PW.8 | Settings | The settings menu is its own page: the five groups as titled lists. Coming back marks the page you came from **Last opened**. Pages have a back link, the path in small text, then the title. Groups a role can't open are hidden, with a line saying so. The save bar docks above the tab bar with Discard; search settings at the bottom |
| PW.9 | Builders | **Read-only on a phone** for the route template editor and the role permissions grid: routes as numbered steps in sentences, permissions as one list per area with Allowed / Not allowed in words. A note says why; **Open on a computer** emails or copies the link. Flows stay editable as sentences (`TmFlowsMobile`) |
| PW.10 | Sidebar on short screens | The workspace switcher at the top, and Settings and the account row at the bottom, stay put; only the links between them scroll, with a fade at either end and a line under the workspace once scrolled. The current page is scrolled into view. The account row opens its menu upward (WHIT-827): Account settings, Language, Light or Dark, Help, Sign out. Below 480px tall, groups fold to the current one (2.5) |
| PW.11 | Installing it, and notifications | More offers “Install … on this phone” once, in the browser only (Android: the browser’s prompt; iPhone: three steps). Icon, name (12 characters) and splash come from the workspace’s branding; Whity’s console uses the Whity mark; “Built on Whity” on the splash only where the plan shows it (section 11). Notifications are asked for once from a card that says what they’re for and that there’s never marketing; the system prompt follows the tap, never on page load. They come in the workspace’s name and open the item. Card `PwInstall` |
| PW.12 | Search | **Owner, 23 Dec 2026:** at the bottom of a phone, near the thumb; one field on every page, never two; it searches this page first and shows a switch to everywhere; “/” commands always work; each screen keeps its own text, and text goes along to a screen that has none. On a computer the field is in the top bar. A phone's top bar holds the logo and the workspace switcher. [54](54-phone-search.md) |

New icons for these: `folder`, `folder-open`, `grid`, `star`, `keyboard`, `checkbox`, `square` (Tabler, in `handoff/icons/`).

## Screens with no card (version 3.4, 13 November 2026)

Answers engineering's list of 13 November ("Screens with no card"). Every card has English and Arabic, light and dark, people-over-50 sizing and one filled main button. Built on the Settings sub-nav of D1 everywhere it appears.

| # | Screen | Choice | Card |
| --- | --- | --- | --- |
| SC.1 | Messages inbox (WHIT-939) | Status tabs (Open, Waiting for customer, Closed) above a list and the conversation side by side from 768px; All, Mine, Unassigned and search over the list. Internal notes full width on amber with a lock and "customers never see notes". An agent's reply waits dashed with "not sent yet", the time it goes, Cancel and Edit. The composer switches Reply / Internal note and turns amber for a note. Assign and Close in the conversation header. Failed sends say why in red with Try again; no reply permission makes the composer a note | `TplMessagesInbox`, `PwMessages` |
| SC.2 | Customer chat box | A plain card on the workspace's page: logo, name, when it replies. Name and email optional on the first message, the bot check in words above Send. Off, ended, too many messages and a failed bot check each say what to do next | `TplChatBox` |
| SC.3 | Settings › Messages | Three cards: Web chat (on, greeting, link), Email (reply address), Incoming email (address and secret). The secret shows once under "Copy it now"; a new secret asks first and says the old one stops at once | `TplSettingsMessages` |
| SC.4 | Approvals › Decided (WHIT-828) | Grouped by day: outcome as icon and word (approved, approved with changes, declined, undone, expired dashed), what the agent asked and any change or reason, who decided and when. Filters for outcome, agent, who decided and when; Export | `TplApprovalsDecided` |
| SC.5 | Edit before approving | One field per argument with the agent's values; invalid input says what to do and "Approve with changes" waits until valid. Irreversible proposals say "Cannot be undone" and never pre-select Approve | `TplApprovalsDecided` |
| SC.6 | Impact plan (WHIT-829) | Each change is a row with its kind in words: Safe, Changes data (with the number of records), Deletes data (solid red). English and Arabic text where people will see words. Tests under the changes; failures turn Approve off and offer "Ask Whity Builder to fix it". Destructive plans need a tick naming what is lost; "Try it on a copy" opens the test copy | `TplImpactPlan` |
| SC.7 | Issuing an agent credential (WHIT-830) | Four steps: name it by its job, who it acts for (always the issuer), the starting grant (held reads Allowed, the rest Ask first, no-undo never Allowed; permissions the issuer lacks can't be given), the key shown once. Done waits for "I've put the key somewhere safe" | `TplAgentCredential` |
| SC.8 | whity-agent desktop app (WHIT-821) | Tray menu; first run (sign in, tools found, choose and agree); tool rows say "as you" or "as an agent" with Disconnect and Put the file back for 7 days; review shows the command or the file before and after, Allow once never default for commands; quick ask and chat; settings; updates ask; problems say what to do. **Owner, 29 Dec 2026 (WHIT-2174):** a change an assistant asks for in the chat is approved once, on a card under the answer; it is the same item as in Waiting for you, deciding in one place settles both, and the assistant hears the outcome and carries on by itself. Money, and what nothing can take back, asks once more inside the card. This replaces "nothing is decided beside the answer" in the desktop app's ADR 0010. | `TplWhityAgent` |
| SC.9 | Saved blocks library (E.21–E.24) | Documents › Saved blocks: name, Synced or Copy, who can use it, where it's used, when it changed. Where it's used is a side panel (published templates "change at next publish", issued documents never). Delete keeps copies in every use and says so | `TplSavedBlocks` |
| SC.10 | Welcome and Create your workspace (M.29) | Three answers on one signed-out card: Create (name, main language, main colour), Waiting (names the workspace, offers no second one), You need an invitation (the exact address, with Copy) | `TplWelcomeWorkspace` |
| SC.11 | Settings › Sign-up and team invites (WHIT-915) | Off, Approval required, Open with one line each; customer-safe roles only, with sign-ups paused when the saved role gains admin permissions; domains as chips; the link. New: Team invites lets a customer company invite its own people up to a number, starting as "Customer team member". The waiting queue on the same page with Approve, Reject and Approve all | `TplSettingsSignup` |
| SC.12 | Join a workspace (WHIT-915) | In the workspace's own brand: name, email, bot check, Join; the confirm page chooses a password or joins with Whity ID. Eight outcome cards with one icon and one next step each. Unknown workspaces look like closed ones | `TplJoinWorkspace` |
| SC.13 | Settings › Public forms (WHIT-906) | Keys list (name and form, short id, allowed sites, last used, status); issue with the allowed sites as chips; the key shown once; revoke asks and names the form that stops. Operators also see the bot check with a write-only secret and the "no bot check" switch off by default | `TplSettingsPublicForms` |
| SC.14 | Passing a plan limit (BM.11) | A warning, never a block. An amber banner across the app for people who can change the plan; Billing shows a meter per limit ("7 of 5", when it starts again), over in amber with stripes and a word. Near (80%) is a quiet note on Billing only. Members see nothing | `TplPlanLimit` |
| SC.15 | Document themes and the picker (WHIT-785, E.44–E.47) | Documents › Document themes: Whity standard, plugin themes and the workspace's own, with a short form (print colour with the contrast check in words, letterhead logo and lines, headings in colour, title face, large print), a live page preview and "Used by n published templates". In a document, the picker lists themes and then "Only for this document" (print colour, letterhead) | `TplDocThemes` |
| SC.16 | Issuing a document from a template (M4c) | From the record: only templates for that kind, then the published template with the record's values in blue and missing fields dashed red; the bar holds the template's own fields and Issue, which explains the number. Edit before issuing makes a letter people can change | `TplIssueDocument` |
| SC.17 | Two-column sign-in (#1734) | From 1024px: brand side at the start, form at the end. Whity's console uses sheets on paper with the plane under the sheet that holds Verify a document. A white-labelled workspace uses its colour, logo and one sentence, no Whity pattern. Under 1024px only the form, with Verify under it | `TplSignInTwoColumn` |
| SC.18 | Whity ID, more screens | Create your Whity ID, the 6-digit email code, offer a passkey once, reset password, choose a workspace (only with more than one), devices, delete with a warning about workspaces you own | `TplWhityIdMore` |

**The earlier cards engineering asked about**

- `TplAgents`, `TplAgentRecord`, `TplAgentPresets`, `TplAgentInstructions` cover the agents admin page (My agents and Everyone's agents), the agent's page and the preset gallery. Still to build to the old ask (WHIT-821): the persona editor's English and Arabic side by side with tone and toolsets, the "a write can't start Allowed" line, "preset updated: review changes", archive and restore, and stopping use revoking credentials. Use `TplAgentInstructions` and `ScopeGrant` for them.
- `TplAppointments` covers the staff day view by person and room, with requests and services. Week, month and the sub-pages follow PW.7 at every width; the booking sheet (Move, Cancel naming the consequence), a time just taken (409), hours and time off still follow the old ask (WHIT-946, brand-ask-calendar).
- `Preferences` and `TplAccountPrefs` are the account page, not the user menu. The user menu is now drawn: `PwShortSidebar` (PW.10).
- `TplPlatformSettings` is the operator's install-wide switches, not the Settings sub-nav. The sub-nav is the left column of every `TplSettings*` card, now with all of D1's groups and pages (`TplSettingsMessages`, `TplSettingsSignup`, `TplSettingsPublicForms`).

## Engineering's questions (version 3.4, 14 November 2026)

| # | Question | Answer |
| --- | --- | --- |
| Q34.1 | "Hosted in the EU" while app.whity.dev isn't hosted in the EU | **Owner: it is hosted in the EU.** WS.18 stands as written: EU servers and database (provider not named), files on Cloudflare R2 (EU), backups on Cloudflare (EU). Put the claims back on the sites: the footer badge linking to Security, "stored in the EU" where it was. No GDPR claim. If the hosting ever changes, the claims come off the same day |
| E.23a | Stable keys for a saved block's per-document parts | Every per-document part gets a key minted once (`pd_` + nanoid) when the creator marks it, and keeps it through edits, moves, reordering, version bumps and translation. Text carries it on the `perDocument` mark; a merge field in `FieldRef.perDocument`; the block lists its parts in `perDocumentParts` with a label in English and Arabic, `required` and a placeholder. Documents store values in `overrides[key]`, never by position. Copying a part inside the block mints a new key; pasting elsewhere drops the mark. Values for parts a newer version removed stay stored and unprinted (`orphanedParts`), so going back restores them. Old rows migrate once: position `i` → `perDocumentParts[i].key`. Contract: `handoff/editor/whity-document.ts` |
| Q34.2 | Privacy page | Still waiting for the lawyer's text and the retention periods. Keep `SitePrivacy`'s design; don't publish the page with `[date]`, `[30]`, `[35]` showing. Until then the footer links to the current page |
| Q34.3 | The store revamp isn't in the repository | **Owner: section 19 is the store.** `19-plugin-store.md` with `TplPluginStore`, `TplPluginDetail`, `TplPluginInstall`, `TplPluginsInstalled` (and the store module moving to Whity ID) is everything; nothing else is coming. Align the store pages to it and close WHIT-831's wait |

## Form printouts (version 3.4, 14 November 2026)

A form's answers printed as a record, which doubles as the approval certificate when the form has an approval route. First asked for a university ethics committee; designed as a generic surface every Whity workspace builds on. Cards: `DocFormPrintout`, `DocFormPrintoutMore`, `DocFormLooks`, `DocFormBlocks`, `TplFormPrintStyle`. Engine work: `handoff/print/FORM-PRINTOUTS.md`.

| # | Decision | Choice |
| --- | --- | --- |
| FP.1 | What it is | **Owner:** generic and customisable for every workspace, not a one-off. Any form prints a clean record automatically from its sections and questions; "Customise in the editor" turns it into a template with the new blocks to rearrange |
| FP.2 | Customisation and plans | **Owner:** paid plans and free trials customise every part (header, office details, decision placement, section headings A–F, question layout, long answers, choices, Yes / No / N/A, empty and N/A, signatures, approvals, footer) on a "Form printouts" tab of the workspace's document theme, with a live preview; a template can change a section. Free workspaces print the standard layout below with their logo and colour. **When a trial ends, new printouts go back to the standard layout; printouts already made never change**. **Changed 21 Nov 2026 (BM.14, section 33 Q13, owner "Accept all"):** customising is free on every plan; there is no trial end to fall back from |
| FP.3 | Standard layout | Letterhead and form title; the decision line on page 1 carrying the office details; questions stacked; choices with every option (☒ / ☐, chosen only above 8); Yes / No / N/A as a word with a mark; N/A sections collapse to one line and unanswered questions print "Not answered"; signatures "Confirmed in Whity" with the drawn signature; approvals as a list; footer with the reference, "Page x of y" and the client's marks |
| FP.4 | Section headings | Six styles: A number and rule, B the Whity mark, C mono eyebrow, D progress rail, E sheet tab, F sheet on its plane. **Owner:** free workspaces use B (the mark's two offset squares carrying the number, in the client's colour); paid plans and trials choose. Like E.45, this lets the print colour reach section headings. **Changed 21 Nov 2026 (FP.2, Q13):** every workspace chooses; B stays the default |
| FP.5 | The decision | **Owner:** both — a short line on top of page 1 and the full block at the end: the decision in words with its mark (Approved, Conditionally approved, Revisions required, Not approved), reference, title, applicant, dates, validity, conditions (always printed, even "None") and the verification QR |
| FP.6 | Approvals | **Owner:** a list with decisions: one row per approver with decision, name, role, date and time. Members who supervise the project are left out automatically, and a "Not counted" line names them and why. Signature cards are the alternative style |
| FP.7 | Signatures | **Owner:** "Confirmed in Whity" with date and time, plus the signature drawn on a touch screen (phone, tablet, laptop touch screen). None drawn: a dashed line and "No drawn signature". Paper lines are an optional third style |
| FP.8 | Questions | **Owner:** stacked and two columns are both options. Number and question 9 pt 600, guidance 8 pt grey, answer 9.5 pt 9 mm in; long answers flow across pages with "continued" and a word count ("142 of 300 words") |
| FP.9 | Empty and N/A | **Owner:** collapse a section answered N/A throughout to one line, and print "Not answered" for an unanswered optional question; themes may hide them or print everything |
| FP.10 | Footer and header | **Owner:** footer with the reference, "Page x of y" and the client's marks (theme images, such as ISO or accreditation); the QR stays in the decision block, with an optional small QR on every page. From page 2 a running header replaces the letterhead |
| FP.11 | Document blocks | Every print block specified at print size, with today's blocks, changed ones and the new ones, in English and Arabic (`DocFormBlocks`) |
| FP.12 | Example organisations | Design System cards use fictional clients (Example University, Example Bakery, Example Clinic). A real organisation's version, with its own crest and marks, is configured in its workspace and kept outside the shared system |
| FP.13 | Whity's address on paper | **Owner, 27 Dec 2026:** one small grey “whity.dev” (6.5pt) at the end of the foot of every printed page and certificate. Automatic: left out where the plan removes “Built on Whity” (BM.5, BM.6); a workspace can choose always or never. Never on till receipts or sheets that fill the page |

## Every surface (version 3.4, 14 November 2026)

A sweep of every route and everything Whity sends or shows outside the app (117 routes against the app map). These were the surfaces with no design; each now has a card, and every row of the app map now names one.

| # | Surface | Choice | Card |
| --- | --- | --- | --- |
| SU.1 | Verifying a document (`verify/[token]`) | The page a printed QR opens: no sign-in, in the issuer’s brand, English or Arabic from the browser. One answer per card: genuine (green seal), a newer version exists (amber), withdrawn or not found (grey, never red). Genuine lists what can be compared with the paper (document, issuer, date, reference, revision, pages) and never the content. Withdrawn is told only to people who can open the record | `TplVerifyDocument` |
| SU.2 | Payment return (`billing/return`) | One centred card with one answer: active (plan, price, renewal, how it was paid, Go to billing), checking (dashed, people can leave), not confirmed yet, failed. Says plainly the plan didn’t change; never “error” | `TplPaymentReturn` |
| SU.2a | Choosing a plan (`billing`, Activate and Change plan) | Owner 23 Nov 2026: a normal cards view, one card per plan with its price, a list of what it comes with (limits first, then features; unlimited said in words) and its button at the bottom; a Monthly / Yearly switch above the cards when any plan is sold yearly, the yearly card saying what it saves, a monthly-only plan saying so. The workspace's own plan is marked Your plan. Buttons are outline (one main button per view) | `TplBilling` |
| SU.3 | Calendar on a computer (WHIT-946) | Day, Week, Month; who and where as filters; Services, Rooms and branches, Hours and time off, Settings as tabs. Week starts on the workspace’s first day; a red line for now; bookings in the primary tint, events grey, waiting for payment dashed. A booking opens a side sheet (Move, Message, Cancel, and what cancelling does to the deposit). A time just taken (409) says so and saves nothing. Several hour ranges a day | `TplCalendarStaff` |
| SU.4 | Agent persona editor (WHIT-821) | Instructions in English and Arabic side by side, 4,000 characters each; tone, language, tool groups, where a person’s grant starts (never Allowed for writes). Preset changes offer “Review the changes” with insertions and deletions. Archive keeps history; Stop using names what stops | `TplAgentPersona` |
| SU.5 | WhatsApp and SMS to customers | Fixed templates with placeholders, English and Arabic, matching the email of the same moment: invoice, reminder, receipt, booking confirmed and reminder, order ready, sign-in code. Buttons open the customer’s page on the workspace’s domain | `MsgCustomerMessages` |
| SU.6 | Link previews (Open Graph) | Whity’s pages: sheets on paper, the lockup, one Readex Pro sentence, the address in mono. A workspace’s public pages: its colour and logo, never Whity’s pattern. Shared documents never preview content: issuer, title or reference, “private link”. Text inside 1080 × 560; generated by Whity Render | `SiteShareCards` |
| SU.7 | The installer in a terminal (WS.20) | Checks, two questions, four steps, the address to open. ✓ green, ✗ red, ! amber, each with one line on what to do and “Nothing was changed” when it stops. No stack traces (`--verbose` for detail); colour only when supported; Arabic when the system is | `SiteInstallerTerminal` |
| SU.8 | Emails, the rest | Bookings (confirmed and moved carry an `.ics` with one UID for the booking’s life; cancelled sends METHOD:CANCEL), form received, form decision with the printout PDF, sign request, join approved and declined, message reply (threads back into Messages). Each in English and Arabic; 25 emails in all | `EmailBookings`, `EmailForms`, `EmailJoining` |
| SU.9 | Cards in dark mode | Every card follows the Design System’s theme, Arabic cards included (they set `dir` and `lang` after load so the theme can apply). Email cards show the emails’ own dark-mode styles; printed pages stay white on a dark ground | all |
| SU.10 | A customer’s own booking (`/booking/[token]`, WHIT-945) | The page every booking email and message links to: no sign-in, in the workspace’s brand, English or Arabic. The booking, then Add to my calendar (main), Move it, Cancel it, and the online deadline in a sentence. Moving: the next days and free times as 44px buttons, taken times crossed out, the button names the new time. Cancelling names what happens to the deposit first; the reason is optional and goes to Messages. Inside the cut-off (24 hours by default) the actions become Message and Call; a time just taken says nothing changed; an old link points to the latest email | `TplBookingManage` |

## The calendar, like Google Calendar (version 3.5, 14 November 2026)

Owner's answers: Day, 4 days, Week, Month and Year; a Google-style left panel; staff choose what colours mean; create, move and resize on the grid like Google; the sidebar collapsed on calendar screens; phones designed too. Cards: `TplCalendarWeek`, `TplCalendarViews`, `TplCalendarEditing`, `TplCalendarPhone`; `TplCalendarStaff` keeps the booking sheet, hours, services, rooms and settings.

| # | Decision | Choice |
| --- | --- | --- |
| CV.1 | The app's sidebar | On calendar screens the sidebar starts as the 56px rail; the menu button opens it, and a person who opens it keeps it open on their calendar |
| CV.2 | The left panel | New booking (the one main button), a mini month with the shown range banded, search, People and Rooms and branches as coloured checkboxes, Also show (team events, time off, cancelled), the time zone. Choices are remembered for each person |
| CV.3 | The bar | Today, ‹ ›, the range as a 22px title, Colour by, the view, and the gear for Services, Rooms and branches, Hours and time off and Settings (the old tabs) |
| CV.4 | Colour by | **Owner:** staff choose Person, Service or Room or branch, for themselves only. Colours from the 2.7 series in order; the matching checkboxes take the colour; the name is always written on the booking, so colour is never the only signal |
| CV.5 | A booking on the grid | A 20% tint with a 4px bar at the start; 13px text: start time and service, then customer and person from 54 minutes; waiting for payment dashed, team events grey, time off striped; overlapping bookings cascade (66% wide, offset) |
| CV.6 | The grid and details | 48px an hour from the earliest opening to the latest closing hour; the week from the workspace's first day; the weekend shaded; All day row; now as a red line with a dot; today filled. Clicking a booking opens its details beside it (when, customer and phone, with, where, paid, how booked; Move, Message, Cancel, Open booking); Esc closes |
| CV.7 | Views | **Owner:** Day, 4 days, Week, Month, Year (keys D, X, W, M, Y). Day adds the room; 4 days starts from the day in view; Month shows up to three bookings a day then “n more”, leave as bars; Year shades each day by bookings in steps of the main colour. View and range remembered per person; Week first |
| CV.8 | Creating | **Owner:** like Google. Click an empty time (the default service's length) or drag; the slot stays dashed until Save; a quick booking beside it (Booking, Event, Time off; service, customer, with, where, “Email a confirmation”); More options opens the full sheet |
| CV.9 | Moving and resizing | Drag in 15-minute steps, across days; pull the bottom edge to change the length; the time shows in a dark label. A customer's booking asks first with “Email the new time” ticked; then Undo for 10 seconds. A busy person warns with Book anyway; a taken room, closed branch or a 409 sends it back and says why |
| CV.10 | Without dragging | Every change also works from Move in the details and with the keys (arrows move the selected booking, Enter saves, Esc cancels); on touch, press and hold half a second |
| CV.11 | On a phone | Day, 3 days (the phone's Week) and Month with the chosen day's list; ☰ opens a drawer with views, Colour by, People, Rooms; bookings open a sheet with Call; + Booking floats on its plane; tap an empty time for New booking; press and hold to move, letting go asks first. 14px on the grid, 17px elsewhere, 56px an hour |
| CV.12 | One calendar | **Owner (16 Nov 2026, merge map):** bookings, team events, meetings, time off and synced events share one calendar and one free/busy (ADR 0018). Also show adds Meetings (on) and Tasks due (off; read from Taskaat, never busy). Meetings with only a start last 60 minutes. Colleagues see titles of what they can open, "Away" for someone else's time off and "Busy" for their synced events. Time off is recorded, not approved. Invoice and form dates stay off the calendar |

## One chat (version 3.5, 14 November 2026)

Owner's answers: team Chat and customer Messages become one, streamlined, with groups, blocks and bots; replies, threads, reactions; files, voice, photos; seen, typing, unread; mentions, pins, search; three panes; bubbles or compact rows as each person chooses. “Blocks” is taken both ways: rich blocks inside messages, and blocking unwanted senders. Cards: `TplChatHub`, `TplChatCompact`, `TplChatParts`, `TplChatPhone`.

| # | Decision | Choice |
| --- | --- | --- |
| UC.1 | One chat | **Owner:** Chat replaces Messages in the sidebar (and is the phone's Chat tab, CH.3). One list for people, groups, customers on any channel (WhatsApp, email, the website chat box, SMS), agents and bots, the channel as a badge on the picture. Tabs: All, Unread, Customers, Team, Groups, Agents and bots; pinned chats on top. Routes: `/admin/messages` redirects to `/chat` |
| UC.2 | Layout | **Owner:** three panes: list 340px, the conversation, and a 360px right pane for details or a thread. Under 1280px the right pane opens over the conversation; on a phone each is its own screen |
| UC.3 | Customer chats | Keep assign, close, Reply or Internal note (warm, dashed, “Only the team sees this”), the channel to send by, and the customer's open orders, bookings and files on the right. Each reply shows which teammate sent it; the customer sees the workspace |
| UC.4 | Bots and agents | Bots follow rules set in Settings › Chat (away reply, welcome menu, order status, stock alerts, hand-over), grey with a Bot tag and the trigger icon, and never decide anything. Agents keep CH.1–CH.2: robot face, Agent tag; a suggested reply waits above the box until a person uses it; changes arrive as approval blocks |
| UC.5 | Blocks in messages | A Whity record (order, invoice, booking), a payment link, booking times, a form to fill, a poll, an approval; live status and only the actions the reader may take |
| UC.6 | Threads | “n replies” under a message opens it in the right pane; “Also send to the chat” posts a reply to both |
| UC.7 | Bubbles or rows | **Owner:** each person chooses in Account › Preferences › Chat, with a live preview. Bubbles by default (rows in channels, WC.4): theirs on the start side on the card, mine on the end side in the main colour's tint. Compact rows: picture, name and time on the start side |
| UC.8 | Details and search | Group details: people, agents (who they work for, what they may do), bots, add, pinned, photos, files and links, Mute, Leave. Search in a chat filters by person, photos, files and links, highlights words and opens the message in place |
| UC.9 | Actions | Hover (or press and hold) shows three quick reactions, more, Reply, Reply in thread and ⋯ (Pin, Copy, Forward, Turn into a task in Taskaat, Edit and Delete for own messages); swiping a message on a phone replies |
| UC.10 | Mentions, files and voice | @ lists the chat's people, agents and bots and @everyone; a mention notifies through mute. + attaches photos and videos, files, records, polls, and in customer chats payment links, forms and booking times. Voice is tap to record, tap Send, and is transcribed; photos send as an album |
| UC.11 | Delivery and reading | Progress on the message; “Not sent” with Try again and nothing lost; two ticks, in the main colour once seen; Seen by lists who; WhatsApp reports reading, email and SMS don't, and the app says so. Typing shows under the last message and in the list; an unread line and “n new” |
| UC.12 | Edit, delete and blocking | “edited” shows; delete for everyone within 2 days leaves “This message was deleted”; email and SMS can't be taken back. Admins can block a customer's number or address (optional spam report) and unblock in Settings › Chat; team members can't be blocked, only muted. Team groups hold people, agents and bots; customers stay in their own chats |
| UC.13 | On a phone | The Chat tab: the list, a conversation, details and a thread as screens; 17px text; press and hold for reactions and actions; Reply or Note and the channel above the box in customer chats |

## US dollars (version 3.5 update, 15 November 2026)

Owner's answer: use US dollars everywhere. Every card, sample, document, email, website page and doc now shows dollars; the components stay currency-aware so a workspace in dinars, riyals or dirhams still gets its own decimals and words. This replaces the earlier JOD-with-3-decimals rules (sections 6.6, 7, WS.1, WS.9, BM.11 and the Money and MoneyInput notes), which now point here.

| # | Decision | Choice |
| --- | --- | --- |
| CU.1 | The currency in designs | **Owner:** US dollars, 2 decimals, Western digits, in English and Arabic: $312.00, $18,652.35. Prices that are still open stay `[price]`; JoFotara and the 16% sales tax stay as features for Jordanian workspaces |
| CU.2 | How money is written | A currency with a symbol puts it before the number with no space ($312.00, €312.00), at the amount's own size and colour; a minus goes before the symbol (−$35.00). A currency without one writes its code and a space (JOD 312.000, SAR 312.00). In Arabic text the amount keeps this left-to-right form, isolated so it never flips; prose can say “312.00 دولار” |
| CU.3 | Amount in words | Follows the document's currency: “Three hundred and one US dollars and sixty cents”, “ثلاثمئة وواحد دولاراً أمريكياً وستون سنتاً”. Dinars keep 1,000 fils; dollars, euros, riyals and dirhams have 100 sub-units |
| CU.4 | Components | `Money`, `MoneyInput`, `Doc`, `DocAmount` and the document tables read the workspace's currency (default USD) for the symbol, decimals and words; `Whity.currencies`, `Whity.moneyText` and `Whity.amountInWords(amount, lang, currency)` are exported. MoneyInput's decimals error names the currency's own count |
| CU.5 | What changed | 130 cards, 20 component notes, the generators, `bundle.js` and `bundle.css`, and docs 04, 07, 12, 13, 16, 17, 23, 25 and 29. Three-decimal sample amounts were rounded to cents, so receipts and invoices still add up |

## Themes (version 3.6, decided 19 November 2026)

Owner's direction (19 Nov 2026): themes are tokens only, in the spirit of Material 3 Expressive and the shadcn/ui customizer; applying a theme is free, the visual editor is paid and part of Whity Studio. Changed 21 Nov 2026 (TH.25): the editor and every other part of the theme system are free in core. The spec is `30-themes.md` (WHIT-1225). Proposed and answered by the owner on 19 Nov 2026; 3.1 and 09 "What stays" are updated to match.

| # | Decision | Decided |
| --- | --- | --- |
| TH.1 | What a theme is | A versioned JSON file with a schema in the repo, never CSS: choices for colour, type, shape, density, elevation and motion, compiled by core into the existing CSS variables. No logo, name, URLs or images (30 §4) |
| TH.2 | Reach | Widens 09 "What stays" from one colour to these six token groups. Status colours, layout, components, icons and the rules that protect people stay (30 §6.4, §7) |
| TH.3 | Seeds | One to three seed colours (primary, secondary, tertiary) and a neutral setting (pure, warm, cool, tinted) give every colour role in light and dark, in OKLCH; any role can be overridden per mode. The main colour (2.8) is the primary seed |
| TH.4 | Schemes | Calm (default, today's look and exactly `TenantTheme`'s output), Tonal, Vibrant, Expressive, Monochrome; contrast Standard or High. **Owner:** accepted as recommended. |
| TH.5 | New colour roles | Add `surface-1`…`surface-5`, primary and secondary containers, and tertiary with its container, to `base.json` |
| TH.6 | Fonts | An allowed list of Latin and Arabic pairs, self-hosted and bundled in the phone app: Noto (default), IBM Plex, Cairo, Tajawal, Almarai, Readex Pro, and Noto Sans with Noto Kufi Arabic. **Owner: headings and body** (against the recommendation of headings only): a theme may set the whole pair, heading and body, on product screens, which changes 3.1. Body 15, 16 or 17px; the A.1 and M.5 minimums hold; title weight 500 or 600; no 700; Arabic at 100%; Geist Mono stays for codes; fonts never reach print (TH.11) |
| TH.7 | Status colours | Fixed in every theme (2.5). **Owner:** accepted as recommended. |
| TH.8 | Shape and density | Shape presets Square, Crisp, Whity (¼ rule, default), Soft, Round, with optional press morphing; density Compact (36px controls), Standard, Comfortable, never below A.1 |
| TH.9 | Elevation | Plane (default), Soft shadow or Flat border in the places 4.3 names; a waiting proposal always looks different from approved work. **Owner:** allowed, as recommended. |
| TH.10 | Motion | Calm (default, 06-motion), Standard springs, Expressive springs with a small overshoot (relaxes "without bounce" for themes that choose it). The person's Animations setting and reduce motion always win. **Owner:** allowed, as recommended. |
| TH.11 | Documents | Print stays under E.44–E.47; a theme sets only the document theme's defaults and the accent comes from its primary; theme fonts don't reach print. **Owner:** accepted as recommended. |
| TH.12 | Inheritance and the person | Whity default, installation theme, chosen theme, workspace adjustments (primary seed and overrides), then the person: light or dark, text size, animations, and a new Higher contrast (7:1). Guard rails last: 4.5:1 text and 3:1 non-text with automatic fallback, A.1 and M.5 minimums, Arabic and RTL. **Owner:** accepted as recommended, with Higher contrast. |
| TH.13 | Plugins and the store | Plugins ship theme files through a new SDK interface (the route-based `PluginThemeInterface` is deprecated); store themes are signed packages; publishers may sell themes through Whity Pay; applying is free. **Owner:** yes, through Whity Pay, as recommended. |
| TH.14 | Free and paid | Free in core: apply any installed theme, set the primary seed and overrides, import a theme file. Whity Studio (paid): live editor, seeds from the logo, presets, import from shadcn and Material Theme Builder, export, preview across key screens, documents and the phone, versions, publishing to the store. **Owner:** accepted as recommended. **Superseded 21 Nov 2026 by TH.25:** all of it is free in core. |

### Theme expansion (decided 21 November 2026)

Proposed in `30-themes.md` §14 (WHIT-1225) and answered by the owner on 21 Nov 2026: "Yes, both" for 14.9 questions 1 and 9; for the additions "Pebble and Cut shapes", "Morph, outline, brisk", "Four Arabic font pairs", "Per-component and density"; a theme per workspace template "Yes"; the order "As recommended".

| # | Decision | Decided |
| --- | --- | --- |
| TH.15 | Free tweaks | A free workspace may pick the shape preset, density and font pair from the allowed lists on top of the chosen theme, like the main colour. Changes TH.14. **Owner:** "Yes, both" |
| TH.16 | Free export | Export the theme in use as a Whity theme file (JSON v1) from the picker, free; re-importing a newer version shows what changed in words. Changes TH.14. **Owner:** "Yes, both" |
| TH.17 | Shape presets | Add Pebble (Soft's cards and dialogs, pill single-line controls) and Cut (45° chamfer at Crisp's sizes, rounded where `corner-shape` is missing). The §3.3 corner rules and the CI shape check cover every preset. **Owner:** "Pebble and Cut shapes" |
| TH.18 | Shape morph | On by default in Round and Pebble: the main button squares while pressed, a selected chip goes pill to rounded. Calm and Off show the end state. **Owner:** "Morph, outline, brisk" |
| TH.19 | Outline elevation and brisk motion | Elevation `outline` (no shadows; 1px borders on floating layers, the plane a 2px border); motion `brisk` (standard springs at 0.8× durations). The person's Animations setting wins. **Owner:** "Morph, outline, brisk" |
| TH.20 | Font pairs | Add `rubik`, `alexandria`, `naskh` (Noto Naskh Arabic with Noto Serif) and `ibm-kufi` (IBM Plex body, Noto Kufi Arabic headings), each with 400/500/600, OFL and its own Arabic metrics. Print keeps E.46. **Owner:** "Four Arabic font pairs" |
| TH.21 | Per-component shape | A theme may give seven families (buttons, fields, chips, cards, dialogs, tables, navigation) their own preset, by name only, never pixels; fields and cards never past Round's cap. Core applies them, and since TH.25 core's editor makes them. **Owner:** "Per-component and density" |
| TH.22 | Density per area and per person | `density.tables` and `density.forms` in the theme; a per-person Compact / Standard / Comfortable choice in Language and display, desktop only, never below A.1. **Owner:** "Per-component and density" |
| TH.23 | Template themes | One theme per workspace template, shipped in the `workspace-templates` package through the plugin theme interface and offered when the workspace is created; a manifest names it with a new optional `theme` key (SDK minor). **Owner:** "Yes" |
| TH.24 | Order of work | Free tweaks and export; presets and morph (with outline and brisk); fonts; template themes; per-component overrides and density; the editor and importers (free since TH.25). One PR per step. **Owner:** "As recommended" |
| TH.25 | The theme system is all core | Decided 21 Nov 2026 with the business model (BM.13–BM.20): Whity Studio for themes moves into core. The theme editor, seed generator, logo colours, presets, importers (shadcn, Tailwind `@theme`, Material Theme Builder), token export, previews, contrast report, versions and publishing are free core features for every workspace, with `settings:write`. Supersedes the paid parts of TH.14 and the free-versus-Studio split in 30-themes §11 and §14.7–14.8. A publisher may still sell a theme through Whity Pay (TH.13). The open-core and Studio product rows outside TH are a separate business-model change |

## Inventory in core (decided 19 November 2026)

Decided by the owner on 19 November 2026 (WHIT-1228, section 31): D1–D8, D10 and D11 as recommended; D9 as IV.24; build as planned, P1–P7 across 0.2.31–0.2.39 with 0.2.39 as the buffer. The owner lifted WHIT-667 for inventory ("Core basics now, spec first").

| # | Decision | Choice |
| --- | --- | --- |
| IV.1 | Scope | Core keeps items, units, places, an append-only ledger of stock moves, levels, reservations, reorder levels, lots, serials and expiry, adjustments, counts, transfers, and simple purchase and sales orders, all in the plugin SDK from the first phase. Costing beyond one simple cost, multi-level production and point of sale are plugins or later. Accounting and supplier bills are core accounting's (section 32), which posts stock through the accounting-export point (IV.22); **changed 21 Nov 2026, owner:** "All into core"; Front Office's stock and purchasing move here (BM.15) |
| IV.2 | The ledger | Every change in stock is a move from one place to another, using virtual places (supplier, customer, loss, found, production, consumed, opening, transit). Moves are never edited or deleted; corrections are reversing moves. Levels are a projection that can be rebuilt from the ledger |
| IV.3 | Quantities | Whole numbers in the base unit's smallest step, like money's minor units; unit conversions are whole-number fractions. No floats anywhere in stock |
| IV.4 | Items and variants | An item has one or more variants; the variant is what has a SKU, barcodes, stock and lines. Items with one variant don't show it. Up to 3 option axes and 100 variants per item (D5) |
| IV.5 | Units | Each item has a base unit and may be bought or sold in others (25 kg bag, box of 12); a barcode can mean a unit, so scanning a box adds 12 |
| IV.6 | Kinds of item | Stocked, consumable, service (no stock, may use consumables), made (has a recipe) |
| IV.7 | Places | Warehouses, shops and branches, with areas inside; a place may belong to an organisational unit, which scopes who sees it and who approves for it (D6) |
| IV.8 | Negative stock | A workspace setting; by default stock may go below zero, shown red, and is fixed by the next count. Serial items never go below zero (D2) |
| IV.9 | Reservations | Confirmed sales orders and plugins reserve stock; available = on hand minus reserved |
| IV.10 | Lots and expiry | Off by default, turned on per item; receipts ask for lot and expiry; first expiring, first out, with the suggestion changeable; warning 7 days before (IN.1) |
| IV.11 | Reorder | A reorder level and order-up-to per variant and place; going below fires one event until it recovers; the Stock assistant proposes purchase orders grouped by supplier, a person approves |
| IV.12 | Purchasing | Purchase order → approval by route if set → print and send → receive in parts, with lots and a delivery note photo → done. Receiving over the order asks (tolerance 0% by default). The supplier bill and the three-way match are core accounting's (AC.13, phase A3), on `TplReceiving`'s billed column |
| IV.13 | Sales | Sales order → confirm (reserves) → deliver in parts → done; returns linked to the delivery. Payment through Whity Pay's payment link when installed, else marked by hand (D4) |
| IV.14 | Adjustments and waste | Reasons from a short list; approval above $25 a line by the branch manager, through routing (N5) |
| IV.15 | Counts | Expected is taken when each line is counted; blind counts are a choice; differences above a value route for approval before posting |
| IV.16 | Transfers | Send and receive in two steps through "on the way", or one step when the setting says so |
| IV.17 | Recipes | One level in core: make a batch, and the consumables a service uses (salons, clinics). Multi-level production is a plugin (D3) |
| IV.18 | Cost | Core keeps a moving average cost per item for stock value; other methods come from costing plugins (D1) |
| IV.19 | Approvals | Orders, adjustments and counts are route subjects; the workspace picks a route per kind in Flows; approving is never a permission, it comes from routing rules. Agents propose; their purchase orders and adjustments are Check first (tier 2) |
| IV.20 | Printing | Purchase order, goods received note, sales order, delivery note, pick list, transfer note, count sheet and labels are documents issued through the document themes, with English and Arabic starters, numbered by document numbering |
| IV.21 | Language | Names are bilingual through the one bilingual text; SKUs, barcodes, lot codes, quantities and amounts stay Western digits and left to right in Arabic; quantity before unit in both languages |
| IV.22 | SDK | Services Items, Locations, Stock, Lots, Orders, Operations, Units; events from `stock.moving` (can veto) and `stock.moved` to `stock.level.below_reorder` and `inventory.order.*`; extension points for costing, accounting export, operation kinds, item fields, barcode parsing, price lists and reorder policy. Plugin moves are namespaced by the host |
| IV.23 | Sidebar | Operations › Inventory, with Purchases and Sales as tabs inside it (D10). Money sits beside it (AC.30); splitting Purchases and Sales out is revisited after accounting's A3 (owner, 21 Nov 2026, Q13 of section 32) |
| IV.24 | Plans | Everything works on Free with up to 100 items, each variant counted separately; Team and above have no item limit. The limit only warns, like every limit since WHIT-932 (SC.14): past it, an amber banner for the people who can change the plan and a meter on Billing; items are still added (D9; warn-only by the owner, 19 November 2026) |

## Accounting in core (decided 21 November 2026)

Decided by the owner on 21 November 2026 (WHIT-1318, section 32), and changed the same day. First: "Core basics, paid plugin" and, for tax, "Jordan first" (Jordan's 16% general sales tax and JoFotara e-invoicing first; other MENA countries later as plugin packs). Then the owner's new approach: "I want to start a new approach... everything is in whity... and core supports almost everything that it makes sense to support... extra usage and users is what is paid, and outside integration plugins are paid like payment gateways, jofotara, etc..." For accounting: "All into core" (multi-currency, fixed assets, budgets and consolidation are free core features; there is no paid accounting plugin), and what is paid is "Seats and volume" plus outside integration plugins (JoFotara, live bank feeds). Answers to section 32's questions: Q3–Q10 and Q12–Q14 "Accept all", as recommended; Q1 a paid JoFotara integration plugin; Q2 dropped; Q6 a volume meter; Q11 "I'll name someone": A1 does not merge until a Jordanian accountant named by the owner has reviewed the chart, and A6 waits the same way for the tax pack and return.

| # | Decision | Choice |
| --- | --- | --- |
| AC.1 | Scope | Core keeps all of accounting: a double-entry ledger, the chart of accounts, journals, periods and closing, sales invoices, credit notes, supplier bills and credits, payments and allocations, bank and cash with statement import and matching, the tax engine with the Jordan pack and its return, stock posting, the reports and export for the accountant, and later multi-currency, fixed assets, budgets and consolidation, all in the plugin SDK from the first phase. Outside integrations are paid plugins: JoFotara and live bank feeds (owner, 21 Nov 2026: "All into core"; "outside integration plugins are paid like payment gateways, jofotara, etc...") |
| AC.2 | Not platform billing | A workspace's own books (`acc_` tables) are separate from how Whity bills its workspaces (`src/Core/Billing`); neither changes the other |
| AC.3 | The ledger | Every money fact is an entry whose debits equal its credits. Entries and lines are never edited or deleted (a trigger on both engines); corrections are reversals; an issued invoice is corrected by a credit note. Monthly balances are a projection that can be rebuilt |
| AC.4 | Audit | Each entry names who posted it, the agent and the person it acted for, its source, the accounting date and the time recorded; entries are hash-chained per workspace so an export can be verified (Q12); master data writes the audit trail |
| AC.5 | Amounts | Whole minor units in the currency's own decimals, as `Money`; no floats. Tax is rounded once per line, half away from zero |
| AC.6 | Currency | One base currency per workspace, fixed at the first posting. Foreign-currency documents, rates and exchange differences are core's multi-currency phase (A7); every document and line stores currency, amount and rate from the start, so A7 needs no migration of them (Q14, changed by "All into core") |
| AC.7 | Periods and closing | Months inside a fiscal year (calendar by default); open, closed (reopened with a reason) or locked (after a filed return or a closed year; reopened by an admin through a route). Closing a year moves profit to retained earnings. One lock date serves the books and the stock |
| AC.8 | Chart of accounts | A tree with plain names and the accountant's codes beside them; seeded from the tax pack when accounting is first opened; the Jordan template in section 32 is the default. A Jordanian accountant the owner names reviews it (Q11: "I'll name someone"; none is named now). A1 merges before the review, and the review tunes the chart afterwards (owner, 22 Nov 2026: "yes merge tuning can come later"). Accounts with lines are archived, never deleted; system roles (receivable, payable, tax, stock, retained earnings and others) have one account each |
| AC.9 | Journals | Sales, purchases, one per bank and cash account, general, stock and opening; plugins add their own. Each numbers its entries through document numbering |
| AC.10 | Manual entries | Drafts that show Balanced, posted by people with the post permission, routed for approval above a threshold or when an agent proposed them; receivable, payable, stock and tax accounts refuse manual lines by default |
| AC.11 | Sales invoices | Draft → approval by route if set → issue (takes a gap-free number, freezes, posts, asks e-invoicing) → paid through allocations; overdue is a view with the Billing assistant's proposed reminder. From items, sales orders and deliveries, or free lines |
| AC.12 | Credit notes | From an issued invoice, all or some lines; linked to stock returns |
| AC.13 | Supplier bills | Typed, made from purchase orders and receipts with the three-way match on `TplReceiving`'s billed column, or proposed by an assistant from a photo; differences above the tolerance route for approval |
| AC.14 | Payments | Money in and out by cash, transfer, CliQ, card, cheque or Whity Pay; allocated to one or more invoices; unallocated money stays as the contact's credit |
| AC.15 | Cheques | Post-dated cheques are a payment method with a due date, held in Cheques to collect or Cheques we wrote until deposited; bounced cheques reopen the invoices (Q7) |
| AC.16 | Bank | Each bank and cash account has a journal; statement files import and the Bookkeeping assistant proposes matches and accounts; a person accepts. Live bank feeds are a paid integration plugin (Q4; owner, 21 Nov 2026) |
| AC.17 | Whity Pay | Pay records a succeeded payment through the SDK with its payment id as the idempotency key: Money at payment providers against Customers owe us, the provider's fee to fees, the payout to the bank; refunds propose a credit note; renewals of subscriptions a workspace sells issue invoices. Merchant-of-record treatment is a setting for the accountant (Q9) |
| AC.18 | Stock in the books | Core's books are the default implementation of IV.22's accounting-export point: perpetual stock at the simple cost of IV.18 (receipts against goods received not billed, deliveries to cost of goods sold, waste and found stock to their accounts); an outside export plugin replaces it; on by default with a switch (Q3) |
| AC.19 | Tax engine | Tax codes carry rate, direction, treatment and the return box, and change by date with a new code; items' tax categories map to codes; contacts may carry an exemption. Countries arrive as tax packs |
| AC.20 | Jordan pack | 16% general sales tax, the reduced, zero-rated and exempt treatments, two-month periods with a monthly option (Q10); special sales tax is not in the first pack. Rates and the return layout are reviewed by a Jordanian accountant the owner names before A6 merges (Q11) |
| AC.21 | The tax return | Prepare (figures by box, each box opens its lines, frozen), download the file and summary, file on the department's portal, mark as filed with its reference (posts the settlement and locks the period), then pay. Whity prepares, the company files |
| AC.22 | E-invoicing | Invoices and credit notes go to the tax authority through the `WorkspaceEInvoicing` extension point; JoFotara is a paid integration plugin, the one JoFotara connection in Whity (Q1; owner, 21 Nov 2026: "outside integration plugins are paid like payment gateways, jofotara, etc..."). Core provides the point, gap-free numbers, the e-invoice fields, the Tax invoice slots for QR and reference, a retry queue, and a plain notice that Jordanian registered sellers must report each invoice |
| AC.23 | Reports | Trial balance, general ledger and account statement, profit and loss, balance sheet, aged receivables and payables (current, 1–30, 31–60, 61–90, over 90), customer and supplier statements, sales tax report, simple cash flow; by period, branch and comparison; every figure opens its lines; PDF, CSV and Excel in English or Arabic |
| AC.24 | Permissions | `accounting:read`, `invoices:*`, `bills:*`, `payments:*`, `accounting:post`, `accounting:close`, `accounting:settings`; a seeded Accountant role for an outside accountant (Q8). Approving is never a permission: invoices, bills, payments, manual entries and reopening are route subjects |
| AC.25 | Agents | The Bookkeeping, Billing and Expense assistants propose entries, bills, matches and reminders; nothing posts without a person; agents' entries and bills are Check first (tier 2) |
| AC.26 | Printing | Invoice, credit note, tax invoice and fiscal credit note (with e-invoicing), receipt, statement, payment reminder, payment voucher and journal entry print through the document themes in English and Arabic, numbered, never changed once issued |
| AC.27 | Language | Account, journal and tax code names are bilingual through the one bilingual text; plain words first, the accountant's term beside them; codes and amounts stay Western digits and left to right; debit before credit at the start side in both languages |
| AC.28 | SDK | Services Accounts, Ledger, Periods, Invoices, Payments, Taxes, Reports; filter hooks `accounting.entry.posting` and `accounting.invoice.issuing`; notifications for entries, invoices, bills, payments, cheques, periods and returns; extension points for e-invoicing, tax packs, chart templates, bank feeds, currency rates, accounting export, reports and plugin document posting. The workspace comes from the call; plugin entries are namespaced by the host |
| AC.29 | Plans | Everything in core accounting works on every plan. What is paid is "Seats and volume" (owner, 21 Nov 2026); accounting's volume meter is invoices issued a month, counted and charged as the business-model decision sets. The JoFotara and bank feeds plugins are priced with the other integrations |
| AC.30 | Sidebar | Operations › Money with tabs Overview, Invoices, Bills, Payments, Accounts, Sales tax, Reports; Purchases and Sales stay inside Inventory, revisited after A3 lands (Q13) |

## Quotes, receipts, trading emails and import (decided 21 November 2026)

Front Office's parts that no core lane covered (BM.15, BM.19), specified in section 34 (WHIT-1320). Decided by the owner on 21 November 2026: **"Accept all"**, so section 34 §9's eight recommendations stand (typed-name acceptance, no reservation on acceptance, revisions keep the number, Operations › Sales for every workspace, the receipt starter now, 5,000 rows inline and 100,000 in the background, the contact import tables copied and dropped, 30 days' validity).

| # | Decision | Choice |
| --- | --- | --- |
| QT.1 | Scope | Quotes are core, free, on every plan and with or without inventory: a priced offer to a customer contact with a valid-until date, sent, accepted or declined, then turned into a sales order (IV.13) or an invoice (AC.11). Not a promise of stock, not a debt |
| QT.2 | Data | `sales_quotes` (one row per revision), `sales_quote_lines` (an item variant or a free line; quantity in base-unit steps, IV.3), `sales_quote_conversions`. Amounts in the row's currency (CU.1–CU.4); tax in basis points until accounting's tax engine, then from the tax code by `tax_category` with no migration. Code in `src/Core/Sales`, never beside platform billing's `invoices` or `QuoteService` |
| QT.3 | Numbers | `QUO-0318` from the sequence allocator (`sales:quote`), taken on first send. A changed sent quote keeps its number as a new revision ("rev 2"); earlier revisions never change |
| QT.4 | Life | Draft → approval by route if set (route subject `sales.quote`) → ready → sent → accepted or declined, or expired after the valid-until date (default 30 days, `sales.quote_valid_days`; a daily job) → converted. Cancel any time before accepted |
| QT.5 | Accepting | The quote's link and QR open a public page in the workspace's brand with no sign-in (SU.1, SU.10, section 16): Accept with a typed name, or Decline with an optional reason. A person can record a decision made by phone. Only the link's hash is stored; the page is rate-limited |
| QT.6 | Turning into | Through the conversion hook `Contribute\WorkspaceQuoteConversion` (`key`, `label`, `canConvert`, `convert`): inventory P5 registers `sales_order`, accounting A2 registers `invoice`, plugins may add their own. One button per available target; with none, the quote stays accepted and says what will be possible. Each target once per quote, in one transaction |
| QT.7 | Stock | Accepting a quote reserves nothing; the sales order it turns into reserves when confirmed |
| QT.8 | Permissions | `quotes:read`, `quotes:write`; converting also needs the target's permission. Granted by capability, never by role name. Approving is the route, never a permission |
| QT.9 | Printing | The `editor.quote` starter becomes record-driven (`TplDocQuote`, English and Arabic, document themes, `QuoteFieldProvider` with the QR to the public page); each revision issues its own copy, never changed |
| QT.10 | SDK and events | Service `Sales\Quotes` (list, get, createDraft, addLines, send, recordDecision, convert, cancel; workspace from the call). Filter `sales.quote.sending`; notifications `sales.quote.created`, `.sent`, `.accepted`, `.declined`, `.expired`, `.converted`, `.cancelled`, with `.async` twins, in the webhook catalogue |
| QT.11 | Agents | Read tools `quotes_list`, `quotes_get`; an agent drafts a quote and proposes sending it; a person accepts (Check first, tier 2) |
| QT.12 | Place | Operations › Sales with tabs Quotes and Sales orders, shown to every workspace; Sales orders appear when inventory is on (amends AC.30 for quotes). Screens follow section 21 until the brand team's cards arrive |
| TR.1 | 80 mm receipt | A seeded starter from `TplReceipt80` on core's 80 mm roll (`PageSizes`), English and Arabic, black only, numbered `RCT-` (`sales:receipt`); the e-invoicing QR slot is filled by the JoFotara plugin (AC.22). It prints a paid sales order (inventory P5) and a payment received (accounting A2); until then it previews with sample data. The A5 receipt stays |
| TR.2 | Trading emails | Quote, invoice, receipt and payment reminder from `handoff/emails/` (EM.1) through `BrandedEmailSender`, in one `TradingEmails` service: the quote email ships with quotes; accounting A2 calls the other three. The quote, invoice and receipt PDFs are attached; one main button (Review and accept, Pay now or View); replies go to the workspace |
| TR.3 | Switches | Each trading email is on by default and the workspace can turn each off (Settings › Emails) |
| TR.4 | Meter | Trading emails count on the messages meter, warn only (BM.17); quotes are not a counted record (Q4) |
| IM.1 | One engine | Core's contact import (WHIT-953) becomes the import engine for every kind: upload (CSV or Excel), match columns (English or Arabic headings, by content), check (nothing changes), import (one transaction, every change recorded), undo for 24 hours (`TplImport`, N3) |
| IM.2 | Data | `import_jobs` and `import_job_changes` replace `contact_imports` and `contact_import_changes`: copied by an idempotent migration, then the old tables dropped |
| IM.3 | Kinds | `contacts` (built), `inventory.items` (items and variants by SKU, then barcode), `inventory.opening_stock` (one opening operation), `inventory.supplier_prices`; `accounting.opening_balances`, the chart, open invoices and bills and bank statements come with the accounting lane on the same engine |
| IM.4 | Extension | A kind implements `Contribute\WorkspaceImportKind` (key, label, permission, targets, plan, apply, undo); core's kinds, the accounting lane and plugins all use it. Custom fields join any kind whose record type has them |
| IM.5 | Size | Up to 5,000 rows and 5 MB while the person waits; up to 100,000 rows and 20 MB as a background job with progress and a notification when done, applied in batches of 1,000. Uploaded rows are cleared after 7 days; the summary stays |
| IM.6 | Undo | For 24 hours: made records go, changed ones get their values back, stock and entries are reversed; refused with a plain reason when what it brought in has been used since (stock moved, a period closed) |
| IM.7 | Permissions | The kind's own write permission (`contacts:import`, `inventory:write`, `accounting:post` for opening balances), checked at upload and again at import |
| IM.8 | Meters | Importing never refuses because of a meter; the check says when the import takes the workspace past its base |
| IM.9 | Front Office | Front Office is retired once quotes, import, the receipt and the trading emails are on `develop`: unpublished from the store, the `plugin.front-office.*` mapping removed from core, no core migration (app.whity.dev holds no `fo_*` data, 21 Nov 2026) |

## Walk-ins, commission and the price list (decided 21 November 2026)

The Salons plugin's features in core (BM.15, Q3; BM.19), specified in section 35 (WHIT-1334). Decided by the owner on 21 November 2026: **"Accept all"**, so section 35 §8's four recommendations stand (the salon setup in the workspace template, service items not counted, commission closed by hand, walk-ins behind a switch). Salons retires on app.whity.dev after the core work deploys ("Yes, after deploy").

| # | Decision | Choice |
| --- | --- | --- |
| SL.1 | Scope | The walk-in queue, commission rates and the price list are core, free, for any business that takes bookings, in general words (staff member, not stylist). The chair price retires: a chair is a staff seat on the seat meter (BM.3, BM.17), read from the daily seat snapshot; core reads no chair count |
| SL.2 | Walk-ins data | `calendar_walkins` holds only the wait (name, phone, service, who they asked for, status `waiting`, `assigning`, `served`, `left`, the booking and contact once served, `legacy_id` for copied rows). Never deleted |
| SL.3 | Walk-ins behaviour | Next free staff member (the one asked for if free, else the first with no booking now) or a chosen one; handing over claims the row, finds or adds the contact by phone, books the service now through `BookingService` without notifying, checks it in, in one transaction. On a workspace switch `calendar.walkins_enabled`, off by default, on in the salon template (owner, Q4, "Accept all") |
| SL.4 | Walk-ins permission | `calendar:front_desk`, granted by capability to roles with `calendar:write` and `contacts:write` |
| SL.5 | Commission data | `calendar_commission_rates`: a staff member's percentage in basis points, `service_id` 0 for every service, one per staff member and service. The report reads done bookings (confirmed and over) each time, per currency, per service line, in the workspace's time zone |
| SL.6 | Commission to the books | Closing an ended period by hand freezes its totals in `calendar_commission_closes` and `calendar_commission_close_lines` (never overlapping, never reopened), fires `calendar.commission.closed` and calls `Contribute\WorkspaceCommissionExpenses` if bound; accounting A3 binds it and posts the expense and payable (owner, Q3, "Accept all") |
| SL.7 | Commission permission | `calendar:commission`, granted by capability to roles with `calendar:manage` |
| SL.8 | Price list | Every calendar service is linked (`item_id`) to an inventory service item (`kind = 'service'`), whose price is the price; the calendar keeps a copy written in the same transaction. Service items don't count on the items meter (owner, Q2, "Accept all"). The printed list is a page of its own until a document starter replaces it |
| SL.9 | Moving the data | One idempotent migration, and `whity-cli calendar:copy-salons`, copy `salons_walkins` and `salons_commission_rates` and the `salons:*` grants to core for every workspace that has them; nothing when the tables are absent. Salons' tables go only when the plugin is uninstalled |
| SL.10 | Retiring Salons | After the core work deploys: on app.whity.dev the `plugin.salons.*` add-on plans 2–4 are retired and their six per-chair prices deactivated (rows kept), and the plugin is turned off and removed through the operator's deploy procedure; in whity-plugins Salons leaves the store and the salon template stops offering it. `PluginSeats` stays for third-party plugins |
| SL.11 | Salon setup | The six-step setup and the ready menus go to the salon workspace template, not core (owner, Q1, "Accept all") |
| SL.12 | Screens | Core block screens in the Calendar group (Walk-ins, Commission, Price list), with Salons' English and Arabic, until the brand team's cards arrive |

## My workspaces and @handles (decided 22 November 2026)

Asked for 22 November 2026: a place where people manage their own workspaces (hand them over, delete them), with workspace slugs becoming @handles per Whity installation, leaving room for cross-workspace communication later. Specified in section 36 (`36-my-workspaces-and-handles.md`, WHIT-1354) and answered the same day: **"Accept all"**, so every question in section 36 §9 stands as recommended. Owners now delete their own workspaces (this replaces the 17 November rule that deleting stays operator-only).

| # | Decision | Proposed |
| --- | --- | --- |
| HD.1 | Handle rules | A workspace's `slug` is its public @handle: `a–z`, `0–9`, `-`, 3–30, starts with a letter, no `--`, stored in lower case, unique on the installation on `LOWER(slug)`; `ws-` is kept for handles Whity makes |
| HD.2 | Reserved | Every first path segment of the web app (generated from `routes.json`, checked in CI), infrastructure and role words, chat words, anything containing `whity`, and the operator's `handles.reserved` list |
| HD.3 | Arabic names | Handles stay Latin; an Arabic name gets a suggested Latin handle the person edits; no machine translation; all-Arabic names are never refused |
| HD.4 | Changing | Owners only, at most once every 30 days; the old handle redirects for 90 days and only the same workspace can take it back meanwhile; audit entry and `tenant.handle_changed` |
| HD.5 | Where it shows | `/@handle` workspace page (the address to share), book, join, chat and form pages, share cards, email footers, subdomain, switcher, My workspaces, Settings; never a security boundary |
| HD.6 | New workspaces | A Handle field on create and sign-up, suggested from the name, optional; a `ws-` workspace's owners are asked to choose one, and the first choice is free of the 30-day rule |
| HD.7 | Moving slugs | One idempotent migration and `whity-cli handles:check`: valid slugs kept, others fixed or given `ws-`, every change held and redirected for 90 days |
| HD.8 | Later addressing | `@handle` on one installation, `@handle@installation` between installations; conversations store the tenant id, never the handle |
| HD.9 | Operators | Operators see, search, change and free any handle; reserved handles can be granted by an operator |
| MW.1 | Place | My workspaces at `/workspaces`, outside any one workspace; from the switcher, the account menu, Ctrl+K and More |
| MW.2 | The list | Groups Yours, Where you work, Where you're a customer; each with logo, name, @handle, role, plan state; offers waiting for you on top; Create workspace is the main button |
| MW.3 | Owners | Rename, change the handle, co-owners, hand over (also to an email), step down, download everything, delete; through `/api/me/workspaces`, the same services as Settings › Owners |
| MW.4 | Leaving | Anyone but the last owner leaves; what they hold is listed first and handed back to the admins; what they made stays under their name; confirmed by a plain dialog |
| MW.5 | Export | Download everything: a ZIP of JSON, CSV, files and issued PDFs with a bilingual README, for owners, link valid 7 days, plugins add parts; no secrets |
| MW.6 | Deleting | Any owner, after an export or a ticked "I don't need a copy", the typed handle and an identity check; 14 days Closing (owners only, read-only, Keep the workspace); then purged with a tombstone row; renewal off at once, cancelled at the end, no refund; on app.whity.dev, backups can hold its data for up to 36 days after that, and on a self-hosted server the operator's own backup rules apply; Whity's invoices and the audit log stay |
| MW.7 | Switcher | Manage workspaces as the last item; @handle under each name; Closing shown and only owners may enter |
| MW.8 | Join (asked for by the owner, 22 December 2026) | Invitations waiting for you are on top of the list, beside ownership offers, with Accept and Decline. Only for addresses your account has confirmed; accepting follows the same rules as the emailed link; the workspace sees Declined and can invite again |
| MW.9 | Invite (asked for by the owner, 22 December 2026) | Invite people from a workspace's page, for whoever may invite there (`users:write`), through the same invitations, limits and roles as Users › Invite people, without switching in |
| MW.10 | Private messages in an export | Direct messages and reviewers' private notes are left out of Download everything, and the export says how many |
| MW.11 | Telling customers | Customers with bookings are told when the 14 days end; bookings inside the 14 days are listed for the owner at the start |
| MW.12 | The workspace's own bucket | Whity leaves the files in a bucket the workspace connected itself, and says so |
| MW.13 | Where owners may delete | On by default only where people can create workspaces; the operator can switch it on elsewhere |
| MW.14 | A deleted workspace's audit log | Kept; how long is set with the open retention question (CO-6) |

## Appointments you can rely on (decided 25 November 2026)

Asked for 25 November 2026: failed-to-attend (FTA) rates and an appointment system that clinics, dentists, salons and similar businesses can rely on. Four areas were chosen: reliability first, clinic features, online booking and the front desk. Specified in section 39 (`39-appointments.md`, WHIT-1408). Decided by the owner on 25 November 2026: **"Accept all"**, so every recommendation in section 39 §13 stands, including clinical visit records (Q10) and offering a freed time to the whole waitlist at once (Q12). AP.1 (version 3.1) stands. Everything here is core and free (BM, 21 November 2026), except the outside integrations it uses: WhatsApp, SMS, calendar sync and the Whity Pay gateway.

| # | Decision | Choice |
| --- | --- | --- |
| AP.2 | Words | "Didn't come" for the mark and "No-show rate" for the rate (Arabic لم يحضر, نسبة عدم الحضور). "FTA" only in help text; the API name is `no_show`. Never shown to the customer (Q1) |
| AP.3 | Attendance | Each booking has `attendance` (`attended` or `no_show`) and, when cancelled, `cancel_kind` (`early`, `late`, `business`). Check in, a walk-in handover and Mark as came set `attended`. Every change records who and when and is audited; agents only propose |
| AP.4 | Marking a no-show | Staff mark Didn't come, helped by the desk's Did they come? list. A booking joins the list `calendar.no_show_grace_minutes` (default 15) after its start. Automatic marking at the end of the day is a switch (`calendar.auto_no_show`), off by default (Q2) |
| AP.5 | Late cancel | A cancel by or for the customer inside `calendar.late_cancel_hours` (default 24) is late. It is allowed online, counted, and the deposit is kept (Q3). One move inside the window is allowed and not counted (Q4). "We cancelled" never counts |
| AP.6 | The rates | Due = came + didn't come + late cancels. No-show rate = didn't come ÷ due; late-cancel rate and missed rate the same way. Unmarked bookings are left out and shown as "Not marked: n", with a note above 10%. Worked out from the bookings each time, in the branch's zone (Q6) |
| AP.7 | Breakdowns | By staff member, service, customer, branch, resource, source, weekday and hour, reminder sent or confirmed, new or returning; periods from this week to 12 months or chosen dates, with a trend against the period before |
| AP.8 | Where it shows | Dashboard widget "Appointments"; a flag on the booking ("Missed 2 of the last 5", always in words); one line on the customer record; Reports › Appointments with CSV; each staff member's own rate; `GET /api/v1/calendar/attendance` and the `calendar.attendance.marked` event |
| AP.9 | Who sees the rates | `calendar:reports`, granted by capability to roles with `calendar:manage`. Every staff member sees their own rate. The flag is visible with `calendar:read` (Q7) |
| AP.10 | Policies | Over `calendar.no_show_window_months` (default 12): the flag is on at 2 misses. A deposit after N misses (`calendar.deposit_policy`, `calendar.deposit_after_no_shows`) and approving their online bookings after N misses (`calendar.approve_policy`, `calendar.approve_after_no_shows`) are switches, off by default, N 2 by default. Never a silent block; the customer is told what to do next. `calendar:manage` can clear a customer's count, and the clearing is recorded (Q5). When Ask for a deposit applies and the service has no deposit, the booking becomes a request; the owner, 28 November 2026: "Make it a request (Recommended)". A request is not paid for until it is accepted, so when both switches apply the booking is a request and no deposit is asked |
| AP.11 | No double bookings | `calendar_holds` takes one row per person or resource a booking uses, over its time with buffers, with a Postgres `btree_gist` exclusion on exclusive rows. The row locks stay for friendly messages; the database refuses any overlapping pair of bookings whoever writes, and a refusal becomes the usual 409. Book anyway makes only the person's row non-exclusive; resources are always exclusive (Q8). **Owner (25 Nov 2026): "Yes, change it (Recommended)".** Time off and busy events stay guarded by the row locks and the re-check; time off over bookings comes in M6 (AP.17) |
| AP.12 | Existing overlaps | The backfill copies overlaps already in the data as non-exclusive and lists them with `whity-cli calendar:overlaps`. Nothing is changed automatically |
| AP.13 | Holds | A payment hold's row carries `expires_at`. Writers clear expired rows for the same holders before inserting, and the expiry job removes them |
| AP.14 | Reminders always go out | The delayed job stays, and a sweep every 5 minutes sends any due, unsent reminder through the same claimed send. Every send is kept with its channel and outcome, and the desk sees it |
| AP.15 | Reminders by default | 24 hours and 2 hours before (`calendar.reminders`), by email always and by WhatsApp or SMS when connected. Each has I'm coming and I can't come links to the manage page, never actions inside the email (EM.1) (Q15) |
| AP.16 | Time zones | A branch can have its own IANA zone (`organizational_units.time_zone`). Without one, the workspace's zone applies. The public page writes the zone out, and adds the visitor's own time when it differs. DST is tested across every change in a year for six zones (Q16) |
| AP.17 | Smaller guarantees | Public bookings carry an `Idempotency-Key` (10 minutes). Saving time off lists the bookings it covers, with Move them or Keep them. A failed external busy source keeps booking open and is shown to the desk and the staff member |
| AP.18 | Resources | Rooms become "Rooms and equipment" (`calendar_resources`: kind room, chair, equipment or other; group; branch). Several of a thing are several rows in a group. A service needs specific resources or any one from a group, possibly several; the first free one is taken, and the desk can change it. The customer never picks a chair (Q9) |
| AP.19 | The person and the service | Each person providing a service can have their own length, buffer after and price. The booking keeps the values it used. The public page shows the person's values, or a range for "anyone" |
| AP.20 | Intake forms | A service names forms to fill on booking or before the visit, for new customers or every visit, required or not. The submission links the booking and contact. The desk sees done, not done or not needed, with Send again and Fill in at the desk (kiosk). A missing form never blocks check-in |
| AP.21 | The visit record | Notes, forms and files for each booking, behind `calendar:visit_notes`, which only an admin grants, on the role's page: they need not hold it, they confirm it's them first, and it is always in the audit log (WHIT-1778). The treating staff member always sees their own. Finish visit signs it, and after that only dated corrections are added. Never shown to customers. Not a medical records system: "stored in the EU", no compliance claims (Q10) |
| AP.22 | Treatment plans | A plan is a customer, a staff member and steps (service, gap in days as a range). Made from a per-service template or by hand. Book the next visit at the end of each visit, or Book all up front. Progress "3 of 6"; a missed step is a no-show like any booking (Q11) |
| AP.23 | Waitlist | Customers or staff add a wish (service, person or anyone, dates, times of day). A freed time is offered to everyone matching at once, by email and WhatsApp or SMS when connected; the first to take it books it under the locks, and the others are told kindly. Staff can offer by hand. A rule, never a decision (Q12) |
| AP.24 | The widget | A script tag opens the booking page in an overlay. Only `/book/*/embed` can be framed, by the sites the workspace lists in Settings › Calendar › Your website (none by default). The link and QR poster stay |
| AP.25 | The cancellation policy | Shown in one sentence before Book, and on the manage page with the exact time ("Free to cancel or move until Tuesday 10:00") |
| AP.26 | Deposits | Per service: none, fixed or a percentage, in the booking's currency (CU.1–CU.4). Kept on a late cancel or no-show; refunded on an early cancel or "we cancelled", each refund one click by `calendar:manage`; applied to the invoice when they came. The settings are core and free; taking money needs Whity Pay's `BookingPaymentStep` (paid gateway). Without a gateway the policy falls back to requests (Q13) |
| AP.27 | The front desk | `/calendar/desk` for `calendar:front_desk`: columns per staff member or resource, or a List. Statuses Expected, Arrived, With staff, Done, Didn't come, each one labelled button (keys I, S, F, N). A side panel shows Waiting now (arrivals and walk-ins), Did they come?, Waitlist and Forms not done. The main button is Add walk-in when walk-ins are on, otherwise New booking |
| AP.28 | Desk speed | Under 300 ms for 30 staff and 400 bookings, in one request, refreshed by a light check every 20 seconds that returns only changes, and at once after the desk's own changes |
| AP.29 | Running late | A late customer is marked with minutes, and nothing moves. A staff member behind lists the rest of their day pushed by that amount, marking what can't move; Move and tell them asks first, then tells each customer. Nothing moves without that click |
| AP.30 | Phone and Arabic | Under 640px the desk is the List with 48px rows, Check in on the row and the rest in a sheet, Add walk-in on its plane, 17px text. Every string has Arabic; Western digits for times, rates and amounts; ranges written "من 10:00 إلى 10:30". Messages are in the customer's language |
| AP.31 | Screens without cards | The desk, reports, waitlist, visit record and plans are built as core screens from `TplCalendarStaff`, `TplCalendarWeek` and the Pw cards until the brand team's cards arrive (Q14) |
| AP.32 | Make invoice | A booking going ahead has Make invoice (`invoices:write`, a person's action; agents are refused). It drafts a sales invoice for the booking's customer, one line for each service at the price the booking kept (the service's item when it has one), made once (`external_ref` `booking:{id}`). An applied deposit (they came, or the visit was finished) is recorded once as a received Whity Pay payment with the provider's reference (`booking-deposit:{id}`) and settles the invoice when the invoice is issued, so the invoice shows it as paid and the rest as due. A kept or refunded deposit never goes on it. The owner, 28 November 2026: "Make invoice (Recommended)" (WHIT-1449) |
| AP.33 | Deposits in another currency | Invoices and payments are in the books' base currency. A booking in another currency is refused with a plain message ("make this one by hand"); nothing is converted. Conversion comes with multi-currency accounting (A7). The owner, 28 November 2026: "Yes, refuse for now (Recommended)" |

## Customer area (decided 25 November 2026)

Asked for 25 November 2026: customer-facing pages, first for learning products and generalised for any plugin. Specified in section 41 (`41-customer-area.md`, WHIT-1414): a signed-in place in the workspace's brand where a customer sees their bookings, bills and messages, and plugins add tabs through `Contribute\PluginCustomerScreensInterface`. Answered the same day: **"Accept all (Recommended)"**, so every question in section 41 §16 stands as recommended.

| # | Decision | Choice |
| --- | --- | --- |
| CA.1 | Address | `/@handle` is the front door; a signed-in customer goes to Home, everyone else sees the workspace page with Sign in; tabs at `/@handle/home`, `/bookings`, `/bills`, `/messages`, `/account`, plugin screens at `/@handle/x/{id}`; the handle never decides access |
| CA.2 | Brand | The workspace's logo, name and main colour on every screen, from the public-page brand; "Built on Whity" only at the foot of Account, removable for free |
| CA.3 | Own domain | Later (CA6): the area at the root of the workspace's own host once sign-in works there; `/@handle` redirects |
| CA.4 | Install | A manifest per workspace (`/@handle/` scope), named and iconed as the workspace (PW.11) |
| CA.5 | Sign-in | `/@handle/sign-in` in the workspace's brand; Whity ID only on Whity Cloud (BM.12); the install's own methods when self-hosted; return to the page asked for |
| CA.6 | Joining | Join in one tap when sign-up is open, Ask to join with approval, a plain message when off; staff can Invite to their account from a contact in any mode |
| CA.7 | Staff as customers | The area always shows the person as a customer of the workspace in the address, capped, own records only; "Open the team app" when they are staff |
| CA.8 | Links stay | Token links keep working without an account; emails add "See it in your account" |
| CA.9 | Whose records | Records whose `contact_id` is a contact with `profile_id` = the person; contacts link at join, by invitation, by hand, or automatically on a verified email or phone only |
| CA.10 | Customer API | `/api/v1/customer-area/{handle}/…`, every query filtered in core by tenant and the person's contacts; another customer's id answers 404 |
| CA.11 | Desktop navigation | Top bar: logo and name, tabs, account menu; no sidebar; More after 6 tabs |
| CA.12 | Phone navigation | Phone tab bar, up to 5; above 5: Home, 3 tabs, More (Account first) |
| CA.13 | When a tab shows | Only with a reason: Bookings when booking is on or they have one; Bills when they have a document; Messages when chat is on or they have a conversation; plugin tabs when they hold the permission; the workspace can hide core tabs except Home and Account |
| CA.14 | Home | Waiting for you, Next booking, latest message, plugin cards, quick actions; plain empty state |
| CA.15 | Bills | One list of quotes, invoices, receipts, credit notes and orders with a Kind filter; Pay now only with a payment plugin, How to pay otherwise |
| CA.16 | Messages | The customer's own conversations, signed in, using the public chat parts; agents still go through approvals |
| CA.17 | Plugin screens | `Contribute\PluginCustomerScreensInterface::getCustomerScreens()`: `placement` tab, home or page; `screen` blocks or embed; a customer-grade `requiredPermission`; optional `count` and `fullScreen` |
| CA.18 | Plugin own records | Deny by default: only routes declared `customer: true` with a customer-grade permission are callable from the area; core hands the plugin the customer's contacts (`Http\CustomerCall`); the test kit's isolation check must pass for Verified plugins; frame tokens are bound to the customer audience |
| CA.19 | Plugin Home cards | Plugins add Home cards by `placement: home` and one-customer "Waiting for you" items through `CustomerAreaNotifier` |
| CA.20 | Phone layout | PW rules: bottom bar, 17px rows of 48px, filters as sheets, actions in a bottom bar, full-screen frames under a slim Close bar |
| CA.21 | Arabic | i18n domain `customer`; customer's language, else the workspace's, else the browser's; Western digits; mirrored bar |
| CA.22 | Settings | Settings › Customer area: on or off, tabs and order, plugin screens, welcome line, How to pay, Preview as a customer, the address and QR |
| CA.23 | Words | Staff say "Customer area" (منطقة العملاء); customers see the business's name and "Your account" (حسابك); tabs Home, Bookings, Bills, Messages, Account |
| CA.24 | Price | Core and free on every plan and self-hosted; customers who sign in count on Whity Cloud's customer meter (BM.3); taking money online needs a payment plugin (BM.16) |

## Workspace templates as plugins (decided 25 November 2026)

Asked for 25 November 2026: a better SDK for workspace templates, with every built-in template moved into its own plugin. Specified in section 40 (`40-workspace-templates-sdk.md`, WHIT-1407) and answered the same day: pipelines "Review routes now (Recommended)"; updates that change something the workspace has "Offer per item" (not the recommendation, which was to keep the workspace's copy and only say so); every other question "Accept all (Recommended)".

| # | Decision | Proposed |
| --- | --- | --- |
| WT.1 | See before applying | Choosing a template card opens "What this adds" from a dry run: each part with Add, Already there, or Can't add and why, in plain words. Apply is the one filled button |
| WT.2 | Updates are offered | When a template a workspace uses gets a new version, a setup point on the dashboard and a line on Settings › Workspace say so, never automatic; "See what's new" opens the same preview: what will be added, and each item that changed in the template with **Use the template's version** for that item alone. Apply update adds only the new pieces |
| WT.3 | Updates keep the person's work | An update never deletes and never brings back what the person deleted; their edits are kept unless they choose Use the template's version on that item, which changes only what the template sets on it and deletes nothing |
| WT.4 | One plugin per template | Each template is its own free plugin carrying its theme, listed on its own in Settings › Plugins ("Clinic template"). It is installed for the platform and on only in the workspaces that use it (owner, 26 Nov 2026: "a plugin(template) should be turned on only for workspaces that need it"; this replaces "on in every workspace"): the picker also lists the templates of installed template plugins that are off in the workspace, choosing one turns its plugin on there, a workspace that already applied a template gets its plugin turned on, and turning one off never deletes what it made (WT.3). Start blank stays in core; the shared `workspace-templates` package is retired once empty. Templates can build on each other (a Dental template on Clinic is an SDK example only), other plugins can add pieces to a template, and a template's pipelines are review routes in Flows (Taskaat boards later) |

## The sales pipeline (decided 1 December 2026)

The owner, 1 December 2026, chose "CRM pipeline next" after the Money screens. Specified in section 42 (`42-crm-pipeline.md`, WHIT-1450): leads, deals, several pipelines with their own stages, a board and a list, a deal page linking quotes, invoices, tasks and appointments, an activity timeline, and pipeline reports. Decided by the owner on 1 December 2026: **"Accept all (Recommended)"**, so every recommendation in section 42 §14 stands. Everything here is core and free (BM, 21 November 2026); mailbox sync, lead-ad connectors and WhatsApp or SMS sends are paid outside integrations.

| # | Decision | Choice |
| --- | --- | --- |
| CR.1 | Words | Lead (عميل محتمل), Deal (صفقة), Pipeline (مسار المبيعات), Stage (مرحلة), Won (تمت), Lost (لم تتم), Owner (المسؤول), Expected close, Chance (فرصة النجاح), Forecast, Activity, Next step, Going quiet. "Opportunity" is never shown |
| CR.2 | Core module before Studio | The pipeline is a core module with `crm_` tables, built before Studio (L1); it registers custom fields record types, tags, search and report sources so Studio views can read deals later |
| CR.3 | Leads | A separate Leads list for unchecked interest (`crm_leads`: new, contacted, converted, not a fit), with an owner and a duplicate hint by email and mobile, never merged on its own (Q1) |
| CR.4 | Lead sources | By hand, a form's "Create a lead" setting, Make a lead from a chat, import kind `crm.leads`, agents' proposals, and plugins through `Leads::capture()` |
| CR.5 | Converting | One dialog, one transaction: the person (matched or new), the company (matched or new), and a deal ticked by default; the lead is kept as the record of where the customer came from, and its activities carry over to the deal |
| CR.6 | Companies | Contacts gain `kind` (person or company), `company_id` (works at), `job_title`, `owner_profile_id` and `website`. One address book: a company is quoted and invoiced like any customer. Existing contacts stay people (Q2) |
| CR.7 | Pipelines and stages | Several pipelines per workspace, each with ordered open stages carrying a chance and going-quiet days. Won and lost are a deal's status, not stages. One default pipeline |
| CR.8 | Starting pipeline | Sales: New 10%, Qualified 25%, Proposal sent 50%, Negotiation 75%, then Won or Lost; lost reasons Price, Chose someone else, No budget, No reply, Not a fit, Other; templates add their own (Q6) |
| CR.9 | A deal | Title, number (DEAL-0042), value and currency, pipeline and stage, chance (the stage's unless set), expected close, owner, main contact and company, other people with roles, source, tags, custom fields, and linked quotes, invoices, tasks, appointments and files |
| CR.10 | Currency | Any currency (CU.1–CU.4), defaulting to the pipeline's or the workspace's. Nothing is converted before multi-currency accounting (A7): totals and reports show one line per currency |
| CR.11 | Moves are recorded | Every stage or status change writes an append-only `crm_deal_moves` row with the value at the time, who and when; the filter hook `crm.deal.stage_changing` may refuse with a plain reason |
| CR.12 | Won and lost | Won confirms the value and date; Lost needs a reason and an optional note; both can be reopened. Agents only propose them |
| CR.13 | Quote accepted | When a customer accepts a quote linked to an open deal, the owner is asked "Quote accepted: mark as won?"; never automatic (`crm.won_on_quote_accept`: ask or never) (Q4) |
| CR.14 | Links to other modules | `sales_quotes.deal_id` and `acc_invoices.deal_id`; tasks are Taskaat tasks linked back to the deal (no second task engine, T.1–T.4); meetings and bookings link through activities |
| CR.15 | Owner | Every deal and lead has one owner, shown by name and avatar; reassigning notifies and is on the timeline; a leaving member's deals are handed over in the removal flow |
| CR.16 | Who sees deals | Everyone with `deals:read` sees all deals by default; the setting "Sales people see only their own" (`crm.own_deals_only`) limits people without `deals:manage` to deals and leads they own or work on, in every screen, report, search and MCP tool (Q3) |
| CR.17 | Permissions | `deals:read`, `deals:write`, `deals:manage`, `deals:reports`, `leads:read`, `leads:write`, granted by capability in a forward migration; route subject `crm.deal_won` for workspaces that want wins above an amount confirmed |
| CR.18 | Where it lives | Operations › Sales with tabs Pipeline (first), Deals, Leads, Quotes, Reports, each shown by its permission (Q6) |
| CR.19 | The board | `@whity/ui/board`; a column per open stage with count and total per currency; cards with title, company, value, owner, close date, next step or "No next step", and "Quiet for n days"; drag with Won and Lost areas, plus keyboard (Space, arrows) and Move to… on every card (as CV.9); Undo after a move; filters in the address; New deal is the filled button |
| CR.20 | The list | Sortable table with the board's filters plus status and pipeline, bulk owner, stage, tag and CSV; saved views My open deals, Closing this month, Going quiet, Won this month |
| CR.21 | The deal page | Header with value, stage stepper, owner, close date, chance, and outline Won and Lost; Log activity is the filled button; tabs Activity, Details, Quotes, Invoices, Tasks, Appointments, Files |
| CR.22 | The timeline | Stored notes, calls, emails, meetings and tasks (`crm_activities`), done or planned with a due time and assignee, plus events read each time from moves, quotes, invoices, bookings, chats and forms (extending `CustomerActivity`); each source only for readers who may see it; on deals, leads, contacts and companies |
| CR.23 | Next steps | Planned activities show first; when due they notify the assignee and enter Waiting for you; a deal with none says "No next step" |
| CR.24 | Reports | Pipeline by stage, forecast by expected close month (weighted and full), win rate by count and value, lost reasons, sales cycle and time in stage, stage conversion, activity, leads; CSV; a Sales pipeline dashboard card. `deals:reports` sees everyone, others their own |
| CR.25 | Customer area | Customers never see deals; they see the deal's quotes and invoices under Bills as today (Q5) |
| CR.26 | Phone | Under 640px: a stage picker with counts and the stage's deals as 48px rows; Move as a sheet of stages, Won and Lost; Call and WhatsApp on the contact line then offer to log the call; PW rules |
| CR.27 | Arabic | Bilingual pipeline, stage and reason names; the board runs in the reading direction; Western digits, isolated amounts and dates through the date helpers |
| CR.28 | Agents and SDK | Tools derived from the `/api/crm/*` routes in the `core.crm` toolset; agent writes are proposals (notes and follow-ups tier 1; deals, moves, wins and losses tier 2); a Sales assistant preset; SDK `Pipelines`, `Deals`, `Activities`, `Leads`, `PipelineReports`, events `crm.*`, extension points `WorkspaceActivityKinds` and `WorkspaceTimelineSource` |
| CR.29 | Later phases | Segments and campaigns (P6) and duplicate merge (P7) get their own spec sections before any build |

## Proposals (decided 2 December 2026)

Specified in section 44 (`44-proposals.md`, WHIT-1465): fill-in-the-blanks quotes priced from the business's real time and costs, with a versioned option catalog, a provider price book, an approved hourly rate and a calibration loop. The owner answered section 13 on 2 December 2026 with "Accept all (Recommended)".

| # | Decision | Choice |
| --- | --- | --- |
| PQ.1 | Words | Proposal (عرض مشروع; agents' proposals become Suggestions, اقتراحات, on screen, Q1), Option (بند), Phase (مرحلة), Includes, Not included, Accepted limits, Needs, Instead of, Shared work, Credit, Hourly rate, Price book, Running costs, Time code |
| PQ.2 | Core and free | Proposals are core and free on every plan: a quote built from a catalog of service options with a written scope, priced from the business's real costs and hours. Outside price feeds and outside e-signature services are paid integrations |
| PQ.3 | Versioned options | Each option has frozen, published versions (name, summary, includes, excludes, limits in English and Arabic, hours or fixed price, feature key); editing makes the next version; a sent proposal points at versions and never changes |
| PQ.4 | Needs and instead of | Options can need other options (picking adds them, removing asks) or replace each other (picking one takes out the other); cycles are refused on publish |
| PQ.5 | Phases | Groups are phases (each its own contract) or headings; each phase becomes its own quote (QT) when sent (Q3) |
| PQ.6 | Building | Start from a template, a past proposal (today's versions and rate) or blank; adjust hours per option with a reason; defaults change only through calibration |
| PQ.7 | Pricing rules | List price = hours × the approved rate, rounded to the catalog's step; shared work (same feature key) is charged once and the rest pay the catalog's reuse share; every reduction is its own visible line |
| PQ.8 | Credits | Automatic from earlier proposals of the same customer or company whose phase was accepted and paid in full (Q9), capped at the catalog's share (default 60%), each source used once; removable with a reason, never added by hand |
| PQ.9 | Care and tax | Optional yearly care as a share of the build price; sales tax through the tax engine (Jordan 16%); running costs are never in our total |
| PQ.10 | Time log | A minimal core time log: time codes and entries, My time with a week grid and a timer, Log time on a Taskaat task; budgets and time billing stay in L7 (Q2) |
| PQ.11 | Hourly rate | Rate = ledger running costs of the chosen accounts ÷ billable hours over a chosen period, ÷ (1 − target margin), rounded up to the step; a typed capacity estimate when hours are too few, marked estimated; one rate per catalog (Q4) |
| PQ.12 | Rate working | The rate page shows each account, the hours by person, the cost per hour, margin and rounding; it shows salary totals, so only `proposals:rates` with books access sees it (Q8) |
| PQ.13 | Rates are approved | Only an approved rate prices proposals; a monthly job or an agent proposes a new rate when it moves more than 5%; it applies to new proposals and to drafts on request, never to sent ones |
| PQ.14 | Calibration | Each accepted option's estimate is compared with the time logged to its code; at 3 or more finished items and a 15% difference, a suggested default (the median) is offered; a person publishes it as a new version |
| PQ.15 | Price book | Provider, item, unit, price, free tier, intro months and renewal price, sizes, source URL, date checked, with an append-only history; older than 90 days warns and asks once when sending (Q6) |
| PQ.16 | Missing prices | A missing provider price is an input a person fills in with a source and date, or marks as quoted by the provider; never guessed; a proposal with an unfilled price cannot be sent |
| PQ.17 | Running costs | From the options' price-book entries: each provider line, the free tier, the first 24 months month by month and the cost after renewal, with the smallest size that fits the typed inputs |
| PQ.18 | Client page and PDF | The quote's public page gains a proposal view; the issued bilingual PDF has the option table per phase, totals, running costs, terms, Annex A (the full scope), a QR to the scope link and signature blocks; right to left in Arabic (Q7) |
| PQ.19 | Scope link | A random token link (hash stored) to a read-only scope page; nothing about the customer goes in the address |
| PQ.20 | Terms | Validity date (default 10 days), sales tax, payment terms (default 50/50), each phase its own contract, anything not written is a change request at the hourly rate, running costs paid by the customer, credits only for paid work |
| PQ.21 | Accepting | Per phase: typed name and tick with time, IP hash and the PDF's hash by default; Ask for a signature uses document signing and stamps (Q5); Accepted on paper with a scan |
| PQ.22 | After acceptance | The deal's owner is asked to mark it won (CR.13); the annex is filed on the deal, contact and customer area; a Taskaat project with a task per accepted option; a billable time code per option; instalment invoices from the phase's quote |
| PQ.23 | Agents | Tools in `core.proposals`; drafts, price updates and time entries tier 1, sending and rate or hours changes tier 2; nothing changes without a person |
| PQ.24 | Build plan | P1 time log, P2 catalog and price book, P3 proposals, P4 rate and calibration, P5 after acceptance and running costs, P6 guided setup; each phase asks the maintainers for migration numbers and an SDK minor |

## The data feed (decided 2 December 2026)

The owner, 1 December 2026, asked how Power BI and similar standards plug into the reporting engine. Specified in section 43 (`43-data-feed-odata.md`, WHIT-1467): a read-only OData v4 feed over report sources, per-person feed keys, and Settings › Connect a tool. Decided by the owner on 2 December 2026: **"Accept all (Recommended)"**, so every recommendation in section 43 §12 stands.

| # | Decision | Choice |
| --- | --- | --- |
| DF.1 | One feed | Whity's data reaches BI tools through one read-only OData v4 feed (`/odata/v1/`), not vendor connectors |
| DF.2 | Datasets | A dataset is a report source with a key column, a change column and keyset paging; it keeps the literal tenant predicate, the existing permission and OU reach |
| DF.3 | Row-level first | Row-level facts and dimensions first; aggregated reports are also offered, flattened |
| DF.4 | Plugins | Plugin `WorkspaceReports` reports appear automatically; row-level plugin datasets come through `Contribute\FeedDatasets` (SDK 1.x) |
| DF.5 | Filters | `$filter` is pushed down only on declared columns, anything else is 501; never assembled into SQL |
| DF.6 | Paging | Server paging of at most 5,000 rows with a signed cursor; no `$skip` |
| DF.7 | Refresh | Incremental refresh by `updated_at`; deletions stay visible for 90 days |
| DF.8 | Money | Decimal in normal units with a currency column; never minor units, never mixed sums |
| DF.9 | Names | Column names are stable English identifiers; labels in both languages go in `$metadata` |
| DF.10 | Staff | Staff appear by name only, with no personal data |
| DF.11 | Feed keys | Per person and workspace, read-only, hashed, shown once, acting with the person's current permissions |
| DF.12 | Sending keys | Basic or Bearer only, never in the address, HTTPS only |
| DF.13 | Expiry | 1-year default; keys that never expire only for owners and admins (Q3) |
| DF.14 | Who makes keys | `feed:use`, granted to Owner, Admin and Accountant by default (Q7); owners see and revoke every key |
| DF.15 | Limits | Rate limits per key and workspace; 2 million rows a day on Free and Team, 20 million on Business and dedicated (Q4) |
| DF.16 | Screens | Settings › Connect a tool with step-by-step instructions per tool; English Power BI and Excel screenshots from the brand team, in both language pages (Q6) |
| DF.17 | Core or paid | The feed is core and free on every plan and self-hosted; the warehouse export and a certified Power BI connector are paid outside integrations (Q1) |
| DF.18 | SAF-T | SAF-T belongs with accounting, as a file, not in the feed |
| DF.19 | First datasets | Money first (Invoices, InvoiceLines, Payments, Contacts, Branches, Accounts), then CRM and bookings (Q2) |
| DF.20 | Google tools | Signed, revocable CSV links per dataset for Google Sheets and Looker Studio (Q5) |

## Marketplace building blocks (decided 2 December 2026)

Specified in section 45 (`45-marketplace-building-blocks.md`, WHIT-1473): the core blocks that let marketplace-style apps (delivery, classifieds, home services, recipes, profiles, loyalty, rentals) be built as plugins without changing core. The owner answered section 45 §16 on 2 December 2026 with "Accept all (Recommended)", so every recommendation stands.

| # | Decision | Choice |
| --- | --- | --- |
| MK.1 | The rule | A block is core when two or more verticals need it; one vertical's need is its plugin; anything calling an outside service is an adapter behind a core interface, so core runs with none installed |
| MK.2 | Platform | A platform is a row (`platforms`) owned by one workspace, over many vendor workspaces; it is not tenant 0 and not a new kind of tenant (Q1, Q11) |
| MK.3 | Platform predicate | Tables a platform owner reads across vendors carry `platform_id` and are listed in `PlatformSharedTables`; the tenant guard accepts a literal `platform_id` predicate only on those |
| MK.4 | What the owner sees | Vendor name, status, plan, platform orders, ledger, statements, posts and reviews; never a vendor's books, contacts, staff, chats or off-platform sales |
| MK.5 | Vendor sign-up | `/@platform/sell`, Whity ID, a new or owned workspace, a core form, verification if required; join mode closed, approval or open; approval is a person's act on Waiting for you |
| MK.6 | Rules and plans | Typed, append-only platform rules from core and plugins; plans a platform sells its vendors go through the subscription path with the platform owner as seller; one platform per workspace at first (Q10) |
| MK.7 | One customer | The person is one profile; `platform_customers` and append-only `customer_consents`; inside each vendor the customer stays a contact |
| MK.8 | Sharing | A vendor sees what fulfils its own orders until 30 days after closing; marketing needs consent per vendor; other vendors see nothing (Q4) |
| MK.9 | Catalogue | Listings make inventory items and variants sellable, with media, add-ons, substitutions; `opening_hours` is one generic table for branches, listings and zones |
| MK.10 | State machine | A core service for orders, field jobs, posts and reviews; plugins add namespaced states and transitions, never remove core's; every transition logged, vetoable and an event |
| MK.11 | Orders | One order per vendor under one checkout; gapless numbers per vendor; inventory sales orders built on `ord_orders` (Q5) |
| MK.12 | Gateway interface | `PaymentGateway` (intents, capture now or later, void, refund, signed webhooks) for a workspace's customers; `PaymentProviderAdapter` and `BillingPortal` keep their jobs; Whity Pay implements all |
| MK.13 | Local payments | A Jordanian card gateway (Q2) and CliQ are paid adapters; cash on delivery is core |
| MK.14 | Capture later | Authorise at order, capture on completion or confirmation, void on cancel; methods without holds are hidden for such orders |
| MK.15 | Platform ledger | Double entry, append-only, hash-chained sub-ledger of who owes whom; named flows from core and plugins; `Money::allocate()`; never inside a vendor's books |
| MK.16 | No stored balance | No wallet, top-up, gift card or store credit in core; refunds to the original method; points never cash out |
| MK.17 | Statements and payouts | Per vendor and mover per period; payout runs approved by a person; sent through a payout rail or a bank file; agents only draft |
| MK.18 | Who takes the money | The platform owner is seller of record for platform orders, with its own legal footing (Q6) |
| MK.19 | Maps | `MapProvider`: straight line in core, OpenStreetMap adapter, Google Maps paid (Q9) |
| MK.20 | Zones | GeoJSON polygons with a bounding box; point-in-polygon in PHP; no PostGIS dependency |
| MK.21 | Movers | Online, offline, busy; location only while online; locations kept 30 days |
| MK.22 | Field jobs | `field_job` (not `job`, which is a background job); stops, offers, proofs; manual, broadcast and nearest-first strategies; plugins add types and strategies |
| MK.23 | Realtime | A core hub on Mercure with long polling as fallback; topic tokens per subscriber; chat moves onto it (Q7) |
| MK.24 | Conversations | On any registered resource type; guests from other workspaces and customers; owned by one workspace; numbers never shown |
| MK.25 | Notifications and messaging | Native push as a core transport; quiet hours; phone one-time-code sign-in and templates through `MessageChannel` |
| MK.26 | Posts | Plugin-registered post types on `DataType` with fields, media, location, price, expiry and moderation; follows and a feed |
| MK.27 | Search and reviews | One search index across workspaces with a Postgres backend (Q8); reviews on any object, buyers only if the platform says so |
| MK.28 | Moderation | One queue for reports, pre-moderated posts and verification; Verified badges say what and until when; hiding is tier 2 for agents |
| MK.29 | Loyalty | Points and stamps, append-only, funder recorded on each earn; redeeming is a promotion on an order, or a reward given at the counter and recorded in the ledger without an order, never cash; wallet passes an adapter |
| MK.30 | Reports | Vendor and platform report sources; datasets added to the section 43 feed through `FeedDatasets`; section 43 unchanged |
| MK.31 | Mobile shell | One Whity app with role modes and server-driven plugin screens; white-label builds are configuration; store ownership decided before client builds; client native modules wait for the business model (Q3) |
| MK.32 | SDK | Every new contract additive in SDK 1.x, with a contract test and a fake; plugins declare running costs; build order MK1–MK15, each asking the maintainers for migration numbers and an SDK minor |

## Connecting business systems (decided 3 December 2026)

The owner asked for Whity "to work with all industry standards... CRMs, ERPs, etc". Specified in section 46 (`46-connecting-business-systems.md`, WHIT-1490). The owner answered section 46 §11 on 3 December 2026 with **"Accept all"**, so every recommendation stands.

| # | Decision | Choice |
| --- | --- | --- |
| CN.1 | Open platform first | API keys, webhooks, then Zapier, Make and n8n, before a connector to any named product (Q1) |
| CN.2 | Core and free | API keys, webhooks, standard files, import presets, SCIM and the automation-tool apps (Q2) |
| CN.3 | Paid | Connectors that call an outside product are paid plugins, per workspace (BM.14, BM.16). API calls count on the meter, which only warns for now (Q2) |
| CN.4 | Which products | HubSpot, Odoo, QuickBooks Online, then Salesforce; names heard from real prospects win over this order (Q3) |
| CN.5 | JoFotara | Its outgoing invoice files move ahead of webhooks if the first Jordanian customers will issue invoices from Whity; an accountant confirms who must report and from when (Q4) |
| CN.6 | Who makes API keys | Owners and admins only at first (Q5) |
| CN.7 | Company sign-in | SAML goes in Whity ID; core only for self-hosted installs that ask (Q6) |

## Work chat (decided 3 December 2026)

The owner: "our chat feature should feel like slack, google chat, etc from work chat environments". Specified in section 47 (`47-work-chat.md`, WHIT-1491). The owner answered section 47 §8 on 3 December 2026 with **"Accept all"**, so every recommendation stands.

| # | Decision | Choice |
| --- | --- | --- |
| WC.1 | Real time | Chat gets live updates over Mercure now, ahead of the marketplace, which reuses the same hub (MK.23). Only a nudge is published, never the message; polling is the fallback (Q1) |
| WC.2 | Channels | Public by default, private one click away (Q2) |
| WC.3 | Who makes channels | Everyone, with an admin switch (Q3) |
| WC.4 | Rows or bubbles | Rows by default in channels, bubbles in direct, group and customer chats; a person's own choice still wins. Changes UC.7's default only (Q4) |
| WC.5 | Exporting private chats | Owners only, with a reason, in the audit log, and off until switched on. A lawyer checks it against Jordan's data protection law before it is built (Q5) |
| WC.6 | History on Free | Kept for good; storage is the meter (BM.11) (Q6) |

## Goals, KPIs, milestones and blockers (decided 4 December 2026)

The owner asked for the program's progress dashboard to become a core feature, so that people "see their business goals, KPIs, Progress, performance, blockages", with release plans in it. Specified in section 48 (`48-goals-and-progress.md`, WHIT-1509). The owner answered section 48 §12 on 4 December 2026 with **"Accept all"**, so every recommendation stands.

| # | Decision | Choice |
| --- | --- | --- |
| GK.1 | Core or paid | Core and free on every plan and self-hosted. Only the certified Power BI connector with its ready-made report is paid (DF.17, BM.14) (Q1) |
| GK.2 | Copy of task facts | Whity may keep a small read-only copy of linked tasks only: no descriptions, comments or evidence, never edited in Whity, can be emptied at any time. Taskaat stays the only task engine (T.3) (Q2) |
| GK.3 | Milestones and releases | They live in Whity, because they join goals, money and people as well as tasks. If Taskaat builds releases, Whity reads those (Q3) |
| GK.4 | Counted deadlines | Counted back from the milestone and shown with the reason; written into Taskaat only when a person presses Use this date (Q4) |
| GK.5 | Performance | Goals, teams and work; no score or ranking of people. A person sees their own numbers, a manager sees the workload (Q5) |
| GK.6 | Who sees goals | All staff see the goals of the workspace and of their own branch or team; amounts and percentages made from restricted data follow that data's permission (Q6) |
| GK.7 | Check-ins | Weekly, monthly as a choice, one quiet reminder (Q7) |
| GK.8 | First KPIs | Invoiced, money received, overdue from customers, value of open deals, win rate, new customers, bookings kept and no-shows, overdue tasks (Q8) |
| GK.9 | Taskaat | Section 48 §9 goes to the Taskaat team now, TK.1 to TK.3 marked as the ones that matter most (Q9) |
| GK.10 | When | G1 and G2 after 0.2.33; G3 and later once Taskaat has answered (Q10) |

## Shared calendars (decided 7 December 2026)

The owner asked for "a tenant wide calendar, OU wide calendar events, and more calendar options that enable academic needs and business needs". Specified in section 49 (`49-shared-calendars.md`, WHIT-1565). The owner answered with **"Accept all"** on 7 December 2026: core and free, asks 1–4 first, public holidays as data files in core.

| # | Decision | Choice |
| --- | --- | --- |
| SH.1 | Core or paid | Core and free on every plan and self-hosted. Built in order: workspace and unit calendars, categories and closures first; periods, working-day maths and public holidays next; the rest after |
| SH.2 | Which calendars | One shared calendar for the workspace and one for each unit; an event names where it belongs, so there is nothing to create first |
| SH.3 | Who sees a unit's events | The people in that unit and in every unit below it, the people whose reach includes it (OuReachResolver), and those who manage every shared calendar. Nobody else |
| SH.4 | Who posts | `calendar:shared_manage` (the roles that run the workspace) posts anywhere and edits categories; `calendar:unit_post` (the same roles, who grant it to others) posts to the units in the person's reach |
| SH.5 | An event | Title and notes in English and Arabic; a category; a first and last day; all day by default, or times; the unit's branch zone, else the workspace's; at most 366 days |
| SH.6 | Not busy | Shared events are nobody's busy time and never block a booking, except closures |
| SH.7 | Categories | Per workspace, up to 30, each with names, a colour from the 2.7 series and whether it closes. Seven to start: Holiday or closure (closes), Term or period, Exam, Deadline, Meeting, Ceremony, Registration window. Archived, never deleted while used |
| SH.8 | Closures | An all-day event in a closing category. A day is closed for a unit when the workspace or that unit or any unit above it has a closure that day. One rule for bookings, opening hours and working days |
| SH.9 | Closures and bookings | No free times on a closed day for staff whose branch is closed (or the workspace); staff can still Book anyway |
| SH.10 | Closures and hours | The workspace's and a branch's hours show each closure day as closed, marked "From the calendar"; a closure wins over hours typed for that date |
| SH.11 | Working days | Not a weekend day and not closed for that unit; counted up to 3 years ahead; in the API now, the SDK in a later step, used by approvals and SLAs later |
| SH.12 | On the calendar | A Shared calendars group in the left panel (workspace first, then units, remembered per person); all-day events as bars in the category's colour (CV.5); timed ones outlined, never filled like a booking; closed days shaded with the title |
| SH.13 | Making one | The quick panel adds Shared event for those who may post; the gear adds a Shared calendars page with categories and upcoming closures |
| SH.14 | Public holidays | Data files in core per country, community-edited; switched on per workspace as closures; Hijri-based dates tentative (dashed) until an admin confirms them |

## Product identity (decided 20 December 2026)

An installation that runs Whity under another product's name (BM.6, BM.10) must not say "Whity" where it means the product.

| # | Decision | Choice |
| --- | --- | --- |
| PI.1 | The product name in strings | Every string that means "the product you are using" says `{product}`: the installation's name (the instance's `site_name`), Whity when none is set. Both languages; the name is written as set, never translated. A workspace's own name still brands its own pages (SC, CA.2), but the product the strings talk about is the installation's |
| PI.2 | What stays Whity | Strings about Whity itself keep the name: "Built on Whity" and its removal (BM.5), Whity ID, Whity Pay and the other Whity services, Whity's own review and signature of plugins, the Whity theme and Whity Blue, and the store and support pages. Server-written sentences (audit, emails, PDFs) follow in their own stage |
| PI.3 | Setting it | Only the people who run the installation set the name, as the instance's `site_name`. Workspaces, plugins and themes never change it |

## Showing what is paid (decided 28 December 2026)

Whoever sees a paid feature, in the product or in a picture of it, is told there that it is paid. Adds to 2.1d; the reference component is `PaidLabel` in `packages/ui`.

| # | Decision | Choice |
| --- | --- | --- |
| PD.1 | The three labels | "Paid plan: [plan name]" / «باقة مدفوعة: [plan name]», naming the lowest plan that has the feature; "Paid add-on" / «إضافة مدفوعة» for what is bought separately; "Paid service" / «خدمة مدفوعة» for work or hosting done for a company. Nothing else |
| PD.2 | Never "Paid" alone | On an invoice the same word means the money has arrived |
| PD.3 | The look | One pill: the card's ground (white in pictures), a thin outline and the words in the text colour, starting with the `paid` icon (Tabler `coins`), never under 14px. It follows the theme inside the product. No lock, crown, star, gold, currency sign or colour of its own. The icon stands alone only where there is no room for words, which are then its tooltip and its name for screen readers |
| PD.4 | Where and when | On the feature's row or card, before anybody clicks. In a picture beside the feature's name, on the same slide; in a video for as long as the feature is on screen; and in the post's text. Never only in small print, the last slide or the first comment |
| PD.5 | No price in the label | Prices stay on the pricing and compare pages, and in the product where the person chooses to buy |
| PD.6 | What is free | Gets no label. When it is free up to a limit, the limit is said where it matters |
| PD.7 | A company's own server | Plan labels don't appear there, because there are no plans. Add-on and service labels do |

## Chats with private people (decided 22 December 2026)

People whose role is private (WHIT-1735), such as the learners of a school, stay out of team chat and can still write to the staff who look after them. Specified in section 51 (`51-chats-with-private-people.md`, WHIT-1737). The owner answered with **"Accept all"** on 22 December 2026.

| # | Decision | Choice |
| --- | --- | --- |
| PV.1 | Two kinds of chat | Team chat is for the people who work here. A private chat has its own way in and looks different to staff. A chat never changes from one to the other |
| PV.2 | Where they live | A kind of conversation of their own (`private`, with `private_chats`), never as team chat members and never as customer conversations. *Technical change of 22 December 2026, not an owner answer: it was "on the guests of WHIT-1594". Team chat and the shared inbox read only their own kinds, so a query that doesn't know about private chats finds nothing* |
| PV.3 | Who may chat | A private person and a member of staff who are on an open list together. A plugin supplies the lists. Never two private people one to one |
| PV.4 | Who writes in a group | Only its managers, to begin with. They can let everyone write, for each group; the workspace can fix it |
| PV.5 | Names | Private people get no list of names. Where everyone writes, those who write show their name (Q1) |
| PV.6 | Private messages to staff | On from the first day; each member of staff can turn them off for themselves and nobody can force them on (Q2) |
| PV.7 | What administrators see | That chats exist, and what someone reports. Reading with a reason is for owners, off until switched on, recorded, told to the chat's staff, and waits for a lawyer's check (Q3) |
| PV.8 | Keeping | Read-only 14 days after the list ends, readable for 12 months, then deleted. The workspace can change both. Differs from WC.6 (Q4) |
| PV.9 | AI apps | Never read these chats and are never added to them. Later they may leave a draft, which the person sends |
| PV.10 | When it shows | Nothing shows in a workspace where no plugin supplies a list. No private person is let in before files, reports and removal are built |

## Skins (decided 22 December 2026)

The owner's direction: "accelerate this general use case of plugin devs using whity for everything and applying a skin for their brand", and "the skin system must be smart and versatile to not limit branding". Specified in section 50 (`50-skins.md`, WHIT-1722). The owner answered section 50 §14 on 22 December 2026 with **"Accept all"**, so every recommendation stands.

| # | Decision | Choice |
| --- | --- | --- |
| SK.1 | Direction | Skins replace "tokens-only themes" as the direction. A theme stays as it is and lives inside a skin; TH.1–TH.25 stay in force for it. A skin is data: no CSS and no scripts (Q1) |
| SK.2 | Own fonts | Allowed, self-hosted woff2 only, with a declared licence. The publisher is responsible for it (Q2) |
| SK.3 | Own components | A product's build may fill places core names. From a build only, never from the store at run time (Q3) |
| SK.4 | Shell and menu | The installation's skin decides them. A workspace may change name, logo, colour and words, and may choose another skin for its look, but not the shell or the menu (Q4) |
| SK.5 | Core or paid | Core and free. Removing "Built on Whity" stays with the plan (BM.5) (Q5) |
| SK.6 | Weights | A skin's own heading font may use its own weights, in headings only. Whity's own faces keep 400, 500 and 600 (3.6) (Q6) |
| SK.7 | Order of work | Skins in the web app and the published SDK first, together: the foundation, then every page before sign-in and the error pages in the same release, and the developer tools (Q7) |

Every page before sign-in, every error page, the offline page and the operator's first steps (`/onboarding`) follow the skin (WHIT-1739, WHIT-1754).

## Splash screens after sign-in (PROPOSED 23 December 2026; the kinds DECIDED the same day)

Asked for by the owner on 23 December 2026: "we want whity to support marketing splash screens on login with dismiss and show later". Specified in section 52 (`52-splash-screens.md`, WHIT-1797). **SP.9 is the owner's decision; the other rows are proposals**, which the owner can still change.

| # | Decision | Proposed |
| --- | --- | --- |
| SP.1 | What it is | One large card over the home page after signing in: a picture, a heading, a short text, one filled main button, Show me later (outline) and Dismiss (plain) |
| SP.2 | Shape | 920px wide on a computer, picture on one side; the whole screen on a phone, buttons at the bottom. Heading 24px, text 18px, buttons 44px, 48px on a phone. A picture that is late or broken is left out, never an empty box |
| SP.3 | Answers | Dismiss: never again, on any device. The main button counts as Dismiss. Show me later and Escape: at the next sign-in |
| SP.4 | Next sign-in | A new sign-in only: not a reload, a new tab or a session that renews itself |
| SP.5 | The moment after sign-in | One queue. One short question (easy mode, EZ.12), then at most one of a set-up or a plugin's question, a splash, a tour. On the home page only, never for somebody who followed a link |
| SP.6 | Never in the way | Nothing opens when the call fails, takes over 3 seconds, or the person has started to click or type |
| SP.7 | Who makes them | People with "Make splash screens", for their workspace; the operator, for all workspaces |
| SP.8 | Who sees them | Staff: all, or chosen roles; for the operator's, all or the people who run each workspace. Never private people or customers |
| SP.9 | The operator's kinds | Required notice, what's new, tips and training, offers and marketing. A required notice always shows, first, on every plan, with a reason in the audit log. A workspace on a paid plan turns each of the others off or on; on a free plan all show. **The owner, 23 Dec 2026:** "make it tiered… so they can keep what they want if paid". Names and details: coordinating agent |
| SP.10 | Fields only | No HTML or scripts. English and Arabic; one language is enough to publish, with a warning (coordinating agent, 23 Dec 2026). Text for the picture is required |
| SP.11 | Links | A page in Whity, or https. The splash says where an outside link leads, and opens it in a new tab |
| SP.12 | States | Draft, published, ended, with a first and last day. A change doesn't bring it back to people who dismissed it; a copy does |
| SP.13 | Numbers | People shown to, opened, dismissed, later. Totals only, never names |
| SP.14 | Plugins | A plugin brings a ready-made splash; an admin publishes it (coordinating agent, 23 Dec 2026). A plugin can take a place in the queue |
| SP.15 | Easy mode | Its sizes, one button and "Not now". The second "Not now" counts as Dismiss (coordinating agent, 23 Dec 2026) |
| SP.16 | Look and motion | The workspace's skin and theme, light and dark. Fades in and moves 8px in 250 ms; still with reduce motion |

## Easy mode (owner, 23 December 2026)

Asked for by the owner on 23 December 2026: easy mode "in whity native also", with "a toggle for dark mode/light mode", and to "ask people clearly about easy mode". Specified in section 53 (`53-easy-mode.md`, WHIT-1799). The owner saw the pictures and the clickable cards the same day and answered "Yes, build it".

**Decided** is what he saw and approved. **Working choice** was not put to him on its own: it is built this way and he can change it. **Open** waits for him.

| # | Decision | Choice | Status |
| --- | --- | --- | --- |
| EZ.1 | What it is | A mode of the same app, for a person: the same addresses, permissions and data. Leaving it is one visible button away on every page. Full stays the default | Decided |
| EZ.2 | Where it is kept | With the account, for all the person's workspaces and devices. Easy, Full, or not answered yet | Working choice |
| EZ.3 | The frame | Replaces the sidebar, search bar and phone tab bar: the workspace's logo and name, Home, All of Whity, Light/Dark, Leave easy mode. On a phone Home, All of Whity and Leave are at the bottom | Decided |
| EZ.4 | Light and dark | Two labelled buttons side by side, the current one filled, always on screen. The same setting as in My settings | Decided |
| EZ.5 | Sizes | Easy screens: 20px text, nothing under 18px, buttons 60px, choices 88px. Ordinary pages in the frame: 18px text, 16px small print, 48px controls. Applies in easy mode only; A.1 stays for the rest | Decided |
| EZ.6 | Home | One thing that is next, with the one filled button, then up to four big actions | Decided |
| EZ.7 | Which actions | Only what the person may do; what they did in the last 90 days first, read from the records. What people press is not recorded | Working choice |
| EZ.8 | The first jobs | Answer what waits, reply to a message, today's bookings, find a person, make an invoice, fill a form; in this order. Approved with the cards, without a remark on each | Decided |
| EZ.9 | Undo or ask | What can be undone happens at once, with Undo on the next page. What can't be undone gets a page that says what will happen and who is told | Decided |
| EZ.10 | Other pages | Open at their own address in the easy frame, larger, with a line that says so | Decided |
| EZ.11 | The question | After sign-in: Easy or Full, each with a picture and a line. "Don't ask me again" starts empty; asked at every sign-in until it is ticked, never on a reload. Nothing is chosen for somebody who hasn't answered before | Decided |
| EZ.12 | Its place | First in the one queue after sign-in (WHIT-1798), on Home. At most one splash or tour may follow it at the same sign-in | Working choice |
| EZ.13 | Workspace settings | What people start with (Full, Easy, or Easy for some roles) and whether they are asked. Full and not asked are built in; an installation or a workspace changes them, never an update. A person's own answer always wins | Open: who is asked. Built as off everywhere until a workspace turns it on |
| EZ.14 | Apps | An app adds actions, what is next and its own easy screens through the SDK (1.252), inside core's frame. It may name roles that start in easy mode. An app that brings its own easy mode says so, and core then asks nothing and hides its own | Working choice |
| EZ.15 | Changing workspace | With more than one workspace, the name at the top is a button that opens a large list, using core's switcher | Decided |
| EZ.16 | Sizes in a group | Cards in one group have the same width and height and line up, on a phone and a computer, in Arabic and English. The tallest sets the height; text is never cut | Decided |
| EZ.17 | A request's facts | The total first with its currency, then up to three main fields, only what the document prints. It says so when there is no amount | Decided |
| EZ.18 | Numbers | Home and the lists count by one rule and in the same words | Decided |
| EZ.19 | The product's logo | Always in the bar, beside the workspace's name when there is more than one; the square mark is enough on a phone. White-labeling and skins change it as in the full app | Decided |
| EZ.20 | Apps' places on Home | Core's actions first; where core has enough to fill the four, two are for apps, in load order | Proposed |

## AI apps asking in their own chat (owner, 2 January 2027)

The owner on 2 January 2027: "Make an option to give AI apps to only ask for approval in their chat not separatly in the UI", then "make it the default for normal accounts", and the same day, narrowing it: "we don't need to remove approval from key actions that don't affect day to day question to exam cyle". This changes the default of 25 December 2026 (WHIT-1892), where every change of an app waited in Whity (WHIT-2352).

**Decided** is the owner's. **Working choice** is how it was built, which he can change.

| # | Decision | Choice | Status |
| --- | --- | --- | --- |
| AK.1 | Three choices for each app | Ask me in the app's chat, Ask me in Whity, or Change things without asking me. The person chooses for their own apps, when connecting and later on Connected AI apps | Decided |
| AK.2 | The default | The chat, for normal accounts. An app whose person chose before keeps that choice; where it can't be known, it keeps asking in Whity | Decided; what counts as known is a working choice |
| AK.3 | What the chat settles | Everyday work only: changes that can be undone and touch nothing sensitive, and what a product marks as its own everyday work. Key actions are approved in Whity, also when the app can show the question | Decided |
| AK.4 | What can never be marked | What a person confirms with their identity, deleting, signing, exporting, money and its documents (invoices, bills, prices), people's accounts, settings, keys, access, members, sharing, links, webhooks, connections, secrets and private answers | Working choice |
| AK.5 | The workspace's rule | "AI apps must be approved in Whity" beats every person's choice and every mark. Workspaces that already required asking keep it | Decided |
| AK.6 | How it asks | Whity's own question, shown by the app, in one plain paragraph that holds everything that will change. An app that can't show it asks in Whity, and the page says so | Working choice |
| AK.7 | After a yes | The change runs at once, with Undo, and the activity log says it was approved in the chat. Nothing waits under Approvals and nobody is notified. After a no nothing happens | Working choice |
| AK.8 | Agents | Unchanged: an agent's changes follow its grant and are approved in Whity | Working choice |

## Carried forward, to be re-confirmed in their own stage

- The name is "Whity", with a capital W, in Latin letters only. There is no Arabic name, logo or brand copy.
