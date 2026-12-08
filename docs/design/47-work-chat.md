# 47 · Chat that works like Slack and Google Chat

**Status: decided by the owner on 3 December 2026 (WHIT-1491): "Accept all", every question in section 8 as recommended.** The register rows are WC.1–WC.6. On 3 December 2026 the owner said: "our chat feature should feel like slack, google chat, etc from work chat environments". W1 (WHIT-1492) is built.

It keeps what is decided: one chat for people, agents, bots and customers (UC.1), agents as marked teammates (CH.1, CH.2), and bubbles or rows as each person's choice (UC.7).

## 1. What chat has today

Direct and group chats, customer conversations in the same list, replies, threads, reactions, mentions and @everyone, pins, mute, files, albums and voice, polls, Whity records, forwarding, turning a message into a Taskaat task, editing and deleting, seen and typing, search inside one chat, browser push, and agents that can hold a message for approval.

That is most of the parts. What makes it feel unlike a work chat is below.

## 2. The gaps against Slack and Google Chat

| Area | Today | A work chat has | Milestone |
| --- | --- | --- | --- |
| Older messages | Only the latest page shows. Scrolling up loads nothing; older lines open only through a quote, a pin or search. | Scroll back through everything | W1 |
| Text | Plain text. A web address is not a link. | Links, bold, italic, code, lists, quotes | W1 |
| Reading | Every line repeats its author, with no days between | Grouped lines, day separators, Jump to latest | W1 |
| Writing | Leaving a chat loses what was typed. The mention list needs the mouse. | Drafts kept; full keyboard use | W1 |
| Speed | The open chat asks every 5 seconds and the list every 15. A sent message waits for the server. | Instant both ways | W2 |
| Channels | None. A group has members only; nobody can find or join one. | Public and private channels with a topic, to browse and join | W3 |
| The list | One list with tabs, newest first | Sections: starred, channels, direct messages; unread in bold | W3 |
| Threads | Open from their message only | A Threads view; follow or stop following | W4 |
| Notifications | All, or muted | All, mentions or nothing, per chat; quiet hours; a status | W4 |
| Search | Inside one chat, by plain matching | Every chat, with filters by person, chat, date and files | W4 |
| Later | – | Save for later, remind me, schedule a message, mark unread | W4 |
| Connections | Agents and bots | Incoming webhooks, link previews, slash commands | W5 |
| Calls | A meeting link by hand | Start a call from a chat | W6 |
| Moving in | – | Bring channels and history from Slack | W6 |

## 3. Everyday feel (W1, web only)

- **Scrolling up loads older messages** and keeps the reader's place.
- **Simple formatting**, using the marks people know from Slack: `*bold*`, `_italic_`, `~struck~`, `` `code` ``, a block between three backticks, and `>` for a quote. `**bold**` works too. The message is still stored as the text that was typed, so old messages, push, search and customer channels do not change. Nothing is ever rendered as HTML.
- **Web addresses are links** that open in a new tab. Only `http` and `https`.
- **Day lines** (Today, Yesterday, then the date), and lines by one person within 5 minutes sit together under one name.
- **Jump to latest**, with a count of what arrived while reading further up.
- **Drafts** stay with their chat on that device, for that person, and go when they sign out. They are on the person's other devices too since W4 (§6).
- **Keyboard:** arrows, Enter and Tab in the mention list; Up in an empty box edits your last message.

## 4. Real time (W2)

Section 45 chose Mercure, which ships inside FrankenPHP, with polling as the fallback (§8.5 there). It replaces the 16 November answer to keep 5-second polling. Chat is the first to use it, so W2 builds the hub and the marketplace reuses it.

- **What is published is a nudge**, never the message: chat id and "something changed". The browser then asks the existing `state` route, which applies membership, what an agent may read, and each person's history limit. A leaked topic shows that a chat is active and nothing more.
- **One stream per person**, so a member who is removed stops hearing at the next message and 10 open chats are one connection.
- **Short-lived tokens** name that one topic and are renewed by the session. Signing out or losing the workspace ends renewal.
- **When the stream is down**, chat goes back to polling by itself. A self-hosted install without Mercure works as today.
- **Sending is immediate:** the message shows at once as Sending, then Sent. A repeat after a lost answer uses the same client id, so nothing is posted twice.
- **Presence:** a dot for a person who has Whity open in a visible tab. Each browser says so once a minute and gets the list back, so a dot can stay for up to two and a half minutes after someone leaves. Each person can turn it off.
- **A slow poll stays as the safety net** while the stream is up: 30 seconds for the list and team chats, 15 for a customer's chat. Queue and scheduler workers run outside the web server and can't publish, so a customer's email or an agent's answer may arrive by the poll.
- **The way in is `/api/live-updates` on the web app**, which holds the token and opens the hub. The hub itself needs no public address.

## 5. Channels (W3)

- **A channel** has a name without spaces (Arabic letters are fine), a topic, and is **public** (any staff member can find, read and join it) or **private** (invited people only, invisible to others). Groups stay as they are: a chat among named people.
- **#general** holds all staff and is made with the workspace; admins can rename it or turn it off. New staff join it and any channels an admin marks as default.
- **Agents never join a public channel by themselves.** A person adds one, with the CH.2 choices.
- **Customers never enter channels** (UC.12).
- **Who may do what:** everyone makes channels, unless an admin limits it. A channel's maker and the admins manage it, archive it and set who may post (for announcements). Making a private channel public is not possible; the reverse is, for an admin.
- **The sidebar inside Chat** has Starred, Channels, Direct messages, Customers, and Agents and bots. Each folds, and each person orders the sections. The All and Unread tabs stay.
- **⌘K** finds channels and people; `#` in a message links a channel.

**Built in WHIT-1496.** What the points above left open:

- Nobody leaves #general; they can mute it. It is made, and people added to it, the first time someone opens Chat. A person who left or was removed from another channel isn't put back by "Add everyone".
- Where only a channel's maker and the admins write, everyone in it still replies in threads.
- An archived channel leaves every list and can be read under All channels › Archived.
- Channels have no "seen by", and who is typing isn't sent out when more than 25 people are in the chat.
- Sections are moved with Move up and Move down in each section's menu, so it works by keyboard and on a phone. There is no dragging. Other tabs and search show one list, so a folded section never hides a match.

## 6. Keeping up (W4) and connections (W5)

- **Search everywhere:** Postgres full-text search over the chats a person can read, with `from:`, `in:`, `before:`, `after:` and `has:file`, and the same as buttons. Arabic matches with and without vowel marks and the common letter forms.
- **Threads view:** the threads a person wrote in, was mentioned in or follows.
- **Notifications:** per chat, All messages, Mentions, or Nothing. Quiet hours follow the person's time zone and days off. A status has an emoji, words and an end time, and follows Away (`src/Api/AwayApiHandler.php`). Keywords can notify like a mention.
- **Save for later, Remind me, Send later, Mark unread.** Reminders arrive in the Inbox.
- **Incoming webhooks:** an address that posts to one channel under a name and a bot tag. It accepts the simple `{"text": "..."}` body that tools already send to Slack, so many work by changing only the address.
- **Whity events in a channel:** "post won deals in #sales", chosen from section 46's event catalogue. The post shows only what everyone in the channel may see.
- **Link previews:** title, site name and picture, fetched by the server with the same address checks as webhooks. A person can remove one, and admins can turn them off. A link to a Whity record becomes a live card that shows each reader what they may see.
- **Slash commands:** `/task`, `/remind`, `/poll`, `/away`, `/meet`, and those that plugins add (additive SDK contract).

**Built in WHIT-1498** (search, Threads and Mark unread):

- Search matches **inside words**, not whole words as PostgreSQL full text does: Arabic writes "the", "and" and "to" onto the next word, so whole-word search would miss "الطحين" for "طحين". An index of three-letter pieces (`pg_trgm`, migration 396) keeps it fast: 20 to 50 ms over 300,000 messages. Where a database user may not add `pg_trgm`, search works without it, more slowly.
- It finds what opening the chats would show: chats you are in, from where you may read; public channels; customer conversations for those who may read them. Also file names and what voice messages say. Agents can't search.
- The operators work in Arabic too: `من:` `في:` `قبل:` `بعد:` `فيه:ملف`. `after:` includes its day. Days are the person's own.
- You follow a thread when you write in it, when someone answers your message, or when it or a reply mentions you. After **Stop following**, only writing in it or following it again brings it back.
- **Mark unread** changes nothing for others: they still see the message as seen. It is for team chats; a customer conversation's state belongs to the team, not to one reader.

**Built in WHIT-1499** (notification levels, keywords, quiet hours and status):

- **Levels** are in a chat's details, **Notify me about**. Mute (UC.8) is now **Mentions**, so a mention still reaches a muted chat. With **Nothing** a mention goes to the Inbox without a push. Customer conversations keep Mute.
- **Keywords** match whole words, unlike search, so "oven" isn't in "ovens"; Arabic's joined "and", "with" and "the" are allowed for. They are per workspace, and only in chats the person is in.
- **Quiet hours** are the person's, in every workspace, and stop every push, not only Chat's: they are checked where pushes are sent. Security notifications always come. Nothing is saved up for the morning; Chat and the Inbox have it.
- **Status** comes with who is active, each minute. It can pause notifications in its workspace while it lasts.
- **Away** shows by itself while it is in force (OR.1), with when the person is back, and their message over the box of a direct chat.

**Built in WHIT-1500** (save, remind, send later and drafts on every device). They are one place in Chat, **Later**, with the parts Saved, To send and Drafts. Only the person sees it.

- **Save and remind** are one list: a reminder is a saved message with a time. A reminder that came stays marked there until **Done**. It comes to the Inbox, and a push follows as for any notice, so quiet hours hold the push and not the reminder.
- **Send later** is the clock beside Send. The message goes out to the minute, in the author's name, with its files; polls and records can't wait. It is checked again then: one that can't go (an archived channel, someone who left the chat) stays in To send with the reason, and the author gets a notice. Someone who left the workspace sends nothing.
- A message sent by the clock does not mark the chat as read for its author.
- **Drafts** go to the server when typing pauses. Words the server hasn't got yet win; after that the server wins, so finishing a draft on the phone clears it on the computer. Text and mentions only, and team chats only; a customer conversation's draft stays on its device.
- Each person keeps at most 300 saved messages, 100 to send and 100 drafts. Agents can use none of it.

**Built in WHIT-1501** (incoming webhooks; on screen **Programs that post here**, in a channel's details):

- The people who look after a channel make and delete them, 20 in a channel at most. One belongs to its channel, so it goes on when the person who made it leaves. An agent can't make one.
- The address is shown once and only its hash is kept. Whoever has it can post to that channel and nothing else: it reads nothing, mentions nobody and can't choose its name or channel. People's notification levels and keywords still apply.
- It reads Slack's `text`, `attachments` and `blocks` for their words, and answers `ok` in plain text, as Slack does. Pictures and buttons are left out.
- 60 messages a minute for each address. Text over 4,000 characters is cut.
- Those who look after the channel can delete what a program posted, within the 2 days anyone has.

**Built in WHIT-1502** (link previews and record cards):

- The first link in a message gets one; a link inside code doesn't. Customer conversations have none, so Whity never opens what a customer sends.
- A worker opens the page, so sending never waits. It reaches public addresses on the usual web ports only, checked again at every redirect and for the picture. Pages up to 3 MB and pictures up to 1.5 MB (JPEG, PNG, WebP, GIF) are read.
- The title, the site's name and the picture are kept for the workspace, so readers' devices never contact the site. They are looked at again when somebody sends the link after 7 days, or after an hour when there was nothing to show. 300 pages an hour for each workspace; past that a link stays plain.
- Cards: documents, meetings, contacts, deals, leads, quotes, proposals, invoices, bills, items and purchase orders. Each is read for the reader when the chat is read. A record that is gone and one they may not see look the same: only its kind shows.
- **Remove the link preview** is in the message's ⋯ menu for its author, and for those who look after the channel when a program posted it. Changing the message to another link brings a new one.
- **Show what web links are about** in Settings › Chat turns web previews off for the workspace. Cards of Whity's own records stay, as nothing leaves Whity for them.
- Agents get the message's words alone.

**Built in WHIT-1503** (slash commands):

- A command is the first thing in the box. `/` lists them; arrows, Enter, Tab and Escape work as in the mention list, and **Commands** is in the + menu. The words written after one fill in what it opens, and stay in the box until it is done. Words that start with a slash but name no command are sent like any others.
- `/task` needs `tasks:write` and links back to the chat. `/poll` asks the question. `/away` sets the status. `/meet` opens the calendar's own dialog at the next half hour with up to 20 of the chat's people invited, and says how many have no calendar here. A meeting link comes with the Call button (W6).
- `/remind` keeps a reminder in the person's own words, 100 at most. It comes to their Inbox and waits in Later until it is done. Nobody else can tell.
- Plugins add commands with `Contribute\PluginChatCommandsInterface` (SDK 1.191): each runs one of the plugin's own routes under the plugin's own permission, as the person. The plugin gets what was typed and which chat, never its messages or people. Its answer is shown to that person only, and they may send it as their own message.
- If the plugins' commands can't be read just then, words that look like a command are not sent to the chat.

**Built in WHIT-1504** (Whity events in a channel; on screen **What Whity posts here**, in a channel's details):

- The people who look after a channel choose from 17 events about sales, money, stock and buying. They can choose only events about records they may see themselves. What is chosen belongs to the channel and goes on when they leave.
- A post says only what happened, such as "Deal won", in each reader's language. The record's card is under it for people who may open the record, and is left out for everyone else.
- The events are `Whity\Core\Events\PublicEvents`, the first part of section 46's public catalogue (X2). Each has a name of its own and follows something that already happened. To add one, add it there and give it words in `channel-news.tsx`.
- Posts come from the outbox, so they show within half a minute, and an event delivered twice is posted once. A channel takes 60 a minute; more than that, as in an import, is left out.
- A proposal's phases are quotes underneath, so accepting one posts the proposal's event and not the quote's as well.

## 7. Calls, history and moving in (W6)

- **Calls:** a Call button makes a meeting link through the workspace's meeting tool and posts it. Whity does not build its own calling.
- **Retention:** keep everything by default. Admins may set a period per channel type. A legal hold stops deletion.
- **Export:** owners can export public channels. Private channels and direct messages need a reason, are recorded in the audit log, and the workspace's people are told that the setting exists.
- **From Slack:** import Slack's own export file. It is JSON with people, channels and messages by day, and [holds links to files, not the files](https://slack.com/help/articles/220556107-How-to-read-Slack-data-exports). Most Slack plans can export public channels only. People are matched by email; the rest show by name with no account.
- **Beside Slack, Teams or Google Chat:** for companies that keep theirs, a connector sends Whity's notices and approvals there. It is a paid plugin (BM.14), on section 46's framework.

## 8. Build plan

| Milestone | Holds | Migrations |
| --- | --- | --- |
| **W1** | Everyday feel (§3) | 0 |
| **W2** | Mercure hub, nudges, immediate sending, presence | 1 |
| **W3** | Channels, sections, browse and join, #general | 2 |
| **W4** | Search, Threads, notification levels, status, quiet hours, save, remind, send later, synced drafts | 3 |
| **W5** | Incoming webhooks, event posts, previews, slash commands | 1–2, one SDK minor |
| **W6** | Calls, retention, export, Slack import | 1–2 |

W2 and W3 can run side by side after W1. W5 needs X2 from section 46 for event posts only.

**Done when:** two browsers in one channel see each other's message in under a second; with Mercure stopped, chat still works by polling; a person removed from a private channel sees nothing new from it; and Arabic, phone width and keyboard-only use are walked for each milestone.

### Questions for the owner (all accepted as recommended, 3 December 2026)

1. **Real time over Mercure now, ahead of the marketplace?** **Recommended: yes.** It is the largest part of the "Slack feel", and the marketplace needs it anyway.
2. **Are channels public by default?** **Recommended: yes**, with private one click away. Open channels are what makes a work chat useful to people who join later.
3. **May everyone make channels?** **Recommended: yes**, with an admin switch.
4. **Compact rows or bubbles for teams?** Slack and Google Chat use rows. **Recommended:** rows by default in channels, bubbles in direct and customer chats. A person's own choice still wins (changes UC.7's default only).
5. **May admins read private chats through export?** **Recommended:** owners only, with a reason, in the audit log, and off until switched on. A lawyer should check this against Jordan's data protection law.
6. **How long is history kept on Free?** **Recommended: for good.** Whity promises that nothing free is taken away (BM.11); storage is the meter. Slack limits history on its free plan, so this is also a selling point.

## 9. Asks for the brand team

- Chat's sidebar with sections and channels, at 340px and on a phone.
- The channel browser, channel details, and the form to make one.
- The Threads view, search results across chats, and the status picker.
- Formatted text, code blocks, link previews, and the sending and failed states, in rows and bubbles.
