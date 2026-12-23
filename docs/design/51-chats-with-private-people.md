# 51 · Chats with private people

**Status: decided by the owner on 22 December 2026 (WHIT-1737): "Accept all", every question in section 13 as recommended.** The register rows are PV.1–PV.10. Building follows the steps in section 14.

Some workspaces hold people who don't work there and whose names are nobody's business: the learners of a school, the members of a support programme. A role can mark them private (WHIT-1735). They must not see team chat or the staff directory. They still need to write to the people who look after them, and those people need to write to all of them at once.

The examples use Learnco, a training company. Its **learners** are private people, its **coaches** are staff, and a **class** is the thing that joins them. Core knows none of these words: a plugin says who belongs together.

## 1. In short

- **Two kinds of chat, never mixed.** Team chat is for the people who work here. A private chat has private people in it, looks different to staff, and has its own way in.
- **A plugin supplies lists.** A list is "these people, looked after by these staff". Being on a list together is the only thing that lets two people chat.
- **One to one:** a learner can write to the coaches on their lists.
- **A group per list:** a coach turns a list into a group with one tap. Its members follow the list.
- **Only managers write, to begin with.** The managers of the list can let everyone write, for each group.
- **The workspace sets limits**, not every choice.
- **AI apps can't read these chats.** They can only leave a draft for the person to send.

## 2. What exists (origin/develop at 39f97bb90)

| Part | What it does today | Use here |
| --- | --- | --- |
| Team chat (`chats`, `chat_members`, `ChatService`) | Direct chats, groups and channels for staff. `chats.posting` is `all` or `managers`, for channels only | The staff side of a private chat, and the same `posting` values |
| Guests (`chat_participants`, `ChatGuests`, `/api/me/conversations`, SDK `ObjectConversations`, WHIT-1594) | People from outside take part in one conversation about a record. Their own row is the whole check; they never touch the team chat routes | The example for the routes of private people, who also start from nothing |
| Customer conversations (`conversations.kind = 'customer'`, sections 16 and 41) | One person and the business, in a shared staff inbox | Not used (section 3) |
| Private roles (`PrivatePeople`, PR #2978, open) | Leaves private people out of core's lists for connected AI apps | Says who is private |
| Live updates, quiet hours, levels, drafts, attachments (section 47) | Built for staff | Reused; guests have pushes and quiet hours, and nothing else yet |
| Customer area, Messages tab (section 41) | A signed-in place for customers | One of the two places the screens appear |

Three gaps matter before anything is built:

1. **A private person can be in team chat today.** `ChatRepository::isStaff()` asks for an active membership of kind `member`. A learner invited with a private role has exactly that, so Chat opens for them and #general adds them. PR #2978, as it stands at 38c1d9a, changes the chat directory for AI apps only. Step 1 closes this for everyone.
2. **Guests see each other.** `ChatGuests` shows every guest's name, and a line when each one joins or leaves. That suits an order with three people, not a class.
3. **A guest can only send text.** No files, edits, deleting or live updates, there is no screen for `/api/me/conversations`, and pushes to guests go out one by one inside the request.

## 3. Where private chats live

**A third kind of conversation, `private`, with its own table** (WHIT-1742). The messages stay in the shared `conversations` and `messages` tables. `private_chats` holds what the managers chose. Who is in a group is asked of the list on every call and stored nowhere else.

> **Technical change of 22 December 2026.** The first version of this section, and PV.2, put private people on the guests of WHIT-1594 (`chat_participants`) with a new column `chats.audience`. That column would have had to be added to every team chat query, and one that was missed would have shown private chats to staff. Team chat already reads only the kind `team` and the shared inbox only `customer`, so a query that doesn't know about private chats finds nothing. There are also no rows to keep in step with the list. The owner's answers in section 13 are the same: this changes how the chats are stored, not how they behave.

| | Team chat with restrictions | Customer conversations | Guests, extended | A kind of its own |
| --- | --- | --- | --- | --- |
| What a private person can reach by default | Everything in Chat, minus what we remember to block | Their own conversation | The conversations they have a row in | The groups of lists they are on now |
| If we forget a check | They see staff | Any staff member with `messages:read` sees their words | Staff see private chats | Nobody sees anything |
| Taken off the list | Remove a member | – | Remove a row | Nothing to remove |
| Work to do | Restrict more than 70 routes, search, the directory, mentions, #general | A second group engine | A check on every team chat query | Its own routes and rules |

`tests/Unit/Chat/ConversationReadersTest.php` lists every query on conversations, messages and their files that names no kind, with the reason it is safe. It fails for a new one until somebody decides.

What was checked for a third kind on 22 December 2026: `conversations.kind` has no CHECK constraint; the SDK has no list of kinds; no outgoing webhook, data feed or connector sends conversations; the phone and desktop apps don't read them; and `/api/chat/inbox` still answers only `team` and `customer`.

## 4. Lists

A private person is usually a **customer** of the workspace, signed in through the customer area. One whose account is an ordinary membership with a private role works the same way.

A plugin declares kinds of list and answers what is on each one (SDK 1.243, additive):

```php
interface PluginChatListsInterface
{
    /** @return list<ChatListSource> one for each kind of list, such as `acme_classes:class` */
    public function getChatLists(): array;
}

interface ChatListSource
{
    /** The plugin's own type, such as `acme_classes:class`. */
    public function type(): string;

    /** Everyone on one list, or null when it is gone. */
    public function list(string $id): ?ChatList;

    /** @return iterable<string> the ids that are open now, for the nightly check */
    public function openIds(): iterable;
}

final class ChatList
{
    public function __construct(
        public readonly string $name,            // or {en, ar}
        /** @var list<ChatListStaff> profile id, manages, takesPrivateMessages */
        public readonly array $staff,
        /** @var list<int> profile ids of the private people */
        public readonly array $people,
        public readonly int $withoutAccount = 0, // shown to managers as a number
        public readonly ?string $endsOn = null,
        /** @var array<string, bool> starting settings for a new group: everyone_writes, reply_privately, show_names, files */
        public readonly array $defaults = [],
    ) {
    }
}
```

The host service `Chat\ChatLists` has `changed($type, $id)`, which the plugin calls after it saves a change, and `group($type, $id)`, which answers the group's id if there is one.

- **Core keeps its own copy** (`chat_lists`, `chat_list_people`) and reads the plugin's answer in a job, within a minute of `changed()`. A nightly check catches a missed call. Every send checks the copy, so chat doesn't slow down or stop with the plugin.
- **A role belongs to the list, not the person.** A learner who helps run another class is staff on that list and a learner on their own. Someone who appears on both sides of one list counts as staff there.
- **A private person can be on the staff side** as a **helper**: they write in the group and see it as its managers do, through the same routes as everybody in it. They still have no team chat, and can't change settings. So they also see the names of everybody in the group. That is somebody's deliberate act, and it happens on the plugin's own list: **the screen that makes a private person a helper says so before it is confirmed**, such as "They will see the names of everybody in this group."
- **Lists overlap.** A class and one of its smaller sets can be two lists with two groups.
- **The plugin is turned off or removed:** its chats become read-only. Nothing is deleted.
- **Many plugins:** each owns its lists. Two people may chat when any open list has them both.

## 5. Who may chat with whom

One rule, in one class (`PrivateChatRule`), asked when a chat opens and at every send:

> A private person and a member of staff may chat one to one while an open list has both of them, and that member of staff takes private messages.

- Two private people can never chat one to one.
- Neither side can search for the other. A learner picks from "Your coaches"; a coach picks from their own classes.
- The same two people have one chat, however many lists they share. Its header says which lists.
- When the last shared list ends or one of them leaves it, the chat becomes read-only, and says why.
- An opened chat shows in nobody's list until something is written in it.
- Staff who take private messages must be the workspace's own staff. A private person who helps on a list (a learner who assists) can write in its group, and not one to one.

## 6. Every control

| Control | Default | Who can change it | Where | What the workspace can limit |
| --- | --- | --- | --- | --- |
| Private chats at all | Off until an administrator turns it on | Administrators | Workspace | – |
| Make a group from a list | Allowed | The list's managers | List | Only administrators may |
| Who writes in the group | **Only managers** | The group's managers | Group | Fix it to "only managers" |
| Reply privately to an announcement | On | The group's managers | Group | Off for all |
| Private messages to me | On | Each member of staff, for themselves | Person | Off for all. It can't be forced on |
| When I usually answer | Not shown | Each member of staff | Person | – |
| Private people see the list of names | **Off** | The group's managers | Group | Fix it to off (this is how it starts) |
| Files from private people | On where they may write; photos, PDF and office documents up to 10 MB | The group's managers | Group | Off, or smaller |
| Pause writing until a time | Not paused | The group's managers | Group | – |
| Stop one person writing in a group | – | The group's managers, for a day, a week or until undone | Group | – |
| Notifications | Section 9 | Each person | Chat | – |
| Read-only after the list ends | 14 days | Administrators | Workspace | – |
| How long it can be read after that | 12 months, then deleted | Administrators | Workspace | – |
| Reading chats with a reason | Off | Owners | Workspace | – |

- **Two levels in core:** the workspace's limits and the group's own setting. A plugin that wants a level between, such as a programme, sends it as `defaults` for new groups. A later change to the defaults doesn't touch groups that exist.
- **A limit wins at once** and shows in the group as a locked row: "Set by Learnco". Loosening it brings back what the group had.
- **Every change of who may write is a line in the group:** "Everyone can write now. Your name shows when you write." Settings show who changed them last.
- **Letting everyone write asks first**, in one sentence: names of those who write become visible to the whole group, on earlier messages too.
- **Back to managers only, the names go again**, on old messages too: a private person then sees "Somebody in the group" instead of another private person's name. Staff still see the names, and everybody sees their own. If everybody may write again, the names return. A workspace's limit does the same.

## 7. In a group

- **Only managers write:** private people see announcements with **Reply privately**, which opens the one-to-one chat with the announcement's author and quotes it. The box is replaced by a line that says so. Nobody else learns that they replied.
- **Everyone writes:** an ordinary group. Threads stay off for now: a guest doesn't see thread-only replies.
- **What a private person sees of others:** the managers' names; how many are in the group; the names of those who write, on their messages, while everyone may write. Never an email, a phone number, who joined or left, or who has read. "Joined" and "left" lines are not written in these groups.
- **What managers see:** the names, which the plugin already shows them, and "Seen by 31 of 43" as a number.
- **Joining late:** a new member reads the whole group from its start, so they have the earlier announcements.
- **Leaving:** a person taken off the list loses the group at once. What they wrote stays, with their name.
- **People can't leave a group themselves**; they can mute it.
- **@everyone** is for managers.
- **Pause** stops private people writing until a time the manager chooses. Managers still can. This is the whole answer for exams and tests: no schedule to keep in step. One-to-one chats are not paused; a coach can turn those off.
- **Not in private chats:** agents, bots, polls, records, webhooks, event posts, web link previews, forwarding a private person's message, and turning a message into a task. Each can come later on its own merits.

## 8. Edits, deletion, reports and blocking

- **Edit and delete** follow UC.12: "edited" shows; both within 2 days of sending. Managers can remove any message in their group at any time, and the group sees "Removed by the managers".
- **What a message said before is kept apart for 30 days** (`private_chat_kept_words`), with its files, whether its author changed it, took it back, or the managers removed it. Otherwise somebody could send a threat, let it be read, and take it back or change it before it is reported. Nothing but a report's copy reads it: not the chat, search, export, AI apps, lists of reports or the audit log. A daily job deletes it, unless an open report holds the message. A message can be changed 20 times at most.
- **Whoever deletes or edits is told so:** "It disappears for everyone here. If somebody reports it, those who handle reports can still see it for 30 days."
- **Report** is on every message, and on the trace of a deleted one for those 30 days, for whoever can read the chat. It asks for a reason from a short list and an optional sentence. It keeps a copy of that message and the five before it, so deleting afterwards doesn't hide it. The message is there in every wording it had in the last 30 days, each with its time and marked "before it was changed" or "taken back"; the five before it only as they are now, because nobody reported those. A decided report can be made again once the words have changed.
- **Who gets it:** in a group, its managers and the people with the new permission `chat:moderate`. When the report is about a manager, or in a one-to-one chat, only `chat:moderate`. It arrives in their Inbox, which says that a report waits and nothing of the chat. The reported person isn't told, and nobody named in a report handles it: not the one it is about, nor the one who made it.
- **`chat:moderate` is for reports alone.** It shows the reported message with the five before it, until the report is decided. It opens no other chat, closed or not. It starts with the roles that hold `settings:write`, and no private role is given it.
- **Two people at least:** private chats can't be turned on until two of the staff hold `chat:moderate`, so that when a report names one of them the other handles it.
- **Fewer than two later** doesn't turn them off: a class in the middle of a term would lose its chats for a staff change. Settings and the Inbox of the owners and of whoever is left say so until there are two again. Taking the permission or the role away is refused only when it would leave nobody while private chats are on. That holds for every such change a person makes: a permission taken from a role, a role deleted, somebody given another role or moved to another place, a role taken from a unit, a unit moved, and an approval for a plugin's role taken back. What the change tells others waits until it is kept. What happens by itself never waits, such as lent access that runs out or a plugin that is turned off; the warning covers that too. Somebody who leaves, is removed or is deactivated goes all the same; the warning covers it.
- **When nobody is left** who may handle a report, the workspace's owners get an Inbox item, "A report needs someone else to handle it", with nothing of the report. An owner the report is about isn't told, like anybody else.
- **When nobody else here could read it, the one who reports is told before sending,** and sees whom to turn to outside the workspace if that is set. The report is kept, and whoever is given the task later finds it waiting. The one it is about never sees it.
- **What they can do:** remove the message, stop someone writing, close a one-to-one chat, or dismiss it. The reporter is told it was handled.
- **Blocking:** a private person can mute anyone and report them, but not block a member of staff, whose announcements they need. A coach can close one chat with one person and open it again; the person sees "This chat is closed" and can report the messages in it. A chat closed after a report is opened again only by somebody who may handle that report; the undoing is in the audit log and shows them nothing of the chat. *(22 December 2026: the list of closed chats for `chat:moderate` was left out, so that the permission is for reports alone.)*
- **Speed limits** for private people: 20 messages in 10 minutes in one chat, and 10 new files an hour.

## 9. Notifications without flooding

| Chat | Private person, by default | Staff, by default |
| --- | --- | --- |
| Announcements | Every one | – |
| A group where everyone writes | Managers' messages and mentions; the rest in one summary at 18:00 | Mentions; the rest in the same summary |
| One to one | Every message | Every message, one notification for each chat, which counts up |

- **Each person chooses for each chat**, with the bell at the top of it: as in the table, every message, or nothing. Only choices that differ are offered. Nothing means no summary and no email either.
- **Never the words, never a private person's name:** a notification can show on a locked phone. It says "3 new messages in Class 4B", "New message from Carla Coach" to a learner, and only "New private message" to a coach. The email says how many wait in which group.
- They keep to each person's quiet hours, which stop the push and not the message (WHIT-1499).
- An announcement not read after 24 hours, by someone with no device on, goes into **one** email a day, at 18:00 in the workspace. All workspaces together send 500 of these a day (a setting of the operator, `private_chats.emails_per_day`, 0 stops them), because sign-in emails use the same mailbox; whoever is left out is told the next day. An announcement older than a week is left alone.
- Pushes to a group go out from a job, not inside the request that sends the message. The job runs 12 seconds later, so somebody with the chat open is not told, and it queues one job for each person.
- **Answering:** a coach can write "Usually answers Sunday to Thursday, 9:00 to 15:00". The learner reads it above the box and again after sending outside those hours: "Sent. The answer may come on Sunday." It promises nothing and measures nobody.
- **Turned off:** the coach shows as "Doesn't take private messages now", with their own sentence, such as office hours. Existing chats are read-only for the learner, and the coach can still write first.

## 10. What administrators see, the record and keeping

- **They see that chats exist, not what is in them:** groups, their managers, number of people, settings, last activity and reports. A one-to-one chat shows as a number only.
- **Content reaches them in two ways:** a report, limited to what it kept; or **Read with a reason**, off by default, which owners switch on. It needs a written reason, opens one chat for 24 hours, is written to the audit log, and tells the chat's staff. This is WC.5's rule for private chats, and needs the same lawyer's check before it is built.
- **The screen says so to everyone**, on first use: who can see this chat, and that a report can bring it to the workspace.
- **Audit log:** group made, settings changed, limits changed, a person stopped, a message removed by a manager, reports and their outcome, and every reading with a reason. Never the words. The two rows about a report name the report and not the chat: in a one-to-one chat only one person can have reported the other. The row for a new report names nobody at all; who decided it is named.
- **Keeping:** 14 days after a list ends its chats are read-only. They can be read for 12 months, then the messages and files are deleted by a nightly job. An open report holds its copy until it is decided. Words changed or taken away go after 30 days (§8). This differs from team chat, which is kept for good (WC.6), because these are private people's words.
  - **The year starts the first night a chat is found read-only**, not on the list's own last day. A list whose date is corrected to long ago still gives everybody the whole year. A one-to-one chat ends with the last list that has both people. When a list goes on, or two people share one again, the day is taken away.
  - **Counted first:** a week before, the chats, messages and files that would go are counted, and the numbers and the day are written to the audit log. The people in the chat see the day from the moment it ends. The deletion checks everything again and writes its own numbers, after every 100 chats and at the end. Neither names a person, a list or a chat. If the audit log can't be written, nothing is planned and the deletion stops for the night.
  - **An open report keeps the whole chat**, and a report always gives a new week: it takes the chat's day away when it is made, and every night until it is decided. Then the chat is counted again and goes a week later, with the report's copy.
  - **A file that can't be deleted** keeps the chat for the next night, which finishes. Copies stay in backups until the backups run out.
  - **While private chats are off, nothing is counted or deleted.** Turned on again, a chat whose day passed gets a new week.
  - Administrators change both periods in Settings: 0 to 30 days to write after a list ends, and 1 to 24 months to read. Before somebody saves a shorter time, the page says how many chats it would delete a week later.
- **A person's own copy:** `/api/me/export` includes what they wrote, not what others wrote to them.

## 11. AI apps, keys and other doors

- **No reading.** The routes carry no permission, so `McpExposure` doesn't offer them. That is a default, so the handlers also refuse a call from a connected app, an agent, a service account or an API key.
- **Writing is a draft.** Later, one tool can take a chat's name and a text and leave a draft for the person. It answers "waiting for you in Whity" and nothing else. The person reads it and presses Send.
- **Agents can't be added** to a private chat, and an agent in team chat can't be told to open one.
- **Tested one by one**, each with a private person and with a connected app: chat search, global search, the Inbox, the directory, mentions, #general, channels and their `#` links, who is active, forwarding, files by address, live topics, drafts and Later, exports, the data feed, and plugin routes.

### Inviting the people on a list (WHIT-1749)

A plugin's list can hold people with no account. A manager may invite them where the workspace allows it. Built after step 4, and of no use to anybody before step 5 is live.

- **Who may:** somebody with the new permission `chat:invite-list` who also manages that open list. Roles that change settings begin with it, so an administrator can give it to the managers' role; the permission alone invites nobody. The workspace has its own switch, off to begin with.
- **Who is invited:** only people the plugin names at that moment. Nobody types an address. The workspace writes the domains to invite at, or chooses any address in so many words. An empty box is never a yes.
- **What they become:** always a customer with a private role that is safe for customers. They accept with the same address, verified.
- **How often:** one email for each person and list in 7 days, and three in all. A link works for 14 days.
- **How many, over the last 24 hours:** 600 for each manager, 1,000 for each workspace and 1,000 for the whole installation, which the operator can change. The rest wait, and the screen says how many and until when.
- **Sign-in and security mail never waits behind invitations.** Google Workspace lets one mailbox send 2,000 messages in 24 hours, to at most 2,000 different outside addresses (500 on a trial account), and stops it for up to 24 hours after that. Its SMTP relay allows 10,000 for each user. So 1,000 leaves half a mailbox for everything else. (Google's documentation, read on 22 December 2026.)
- **Before sending** the manager confirms the number. A job sends them, and an administrator can stop what is waiting.
- **What the manager sees** of each person: "has an account here", "invited" or "not invited", and nothing about other workspaces.
- Every sending is in the audit log. AI apps, agents and API keys are refused.

As built (SDK 1.246, migration 475):

- The plugin's source implements `Chat\ChatListInviteSource`. When somebody accepts, `membership.customer_joined` carries `annotations.chat_list`, and the plugin stores the profile.
- Settings › Private chats has the switch, the role they get and the domains. The switch needs a role, the customer area, and at least one domain or "any address", on the server too. The page offers the domain of the administrator's own confirmed address, unless it is a public mail service. The operator's limit for the installation is `private_chats.invitations_per_day` in System settings; 0 stops all.
- The list is asked again just before each email, so whoever left it gets none. After an email that fails, sending rests for 10 minutes; after five tries that person is left out.
- Somebody who declined, or whose invitation a member of staff withdrew, isn't invited again.
- The link stops when the workspace turns the switch off or the role is no longer safe for customers, and the accept page says so. **Every link now says why it doesn't work:** unknown, used, expired, replaced, withdrawn or closed. Too many tries and a server that doesn't answer are said apart, because they say nothing about the link. This holds for every invitation, not only these.

## 12. Screens

Phones first, Arabic first; section 26 and UC.13 sizes.

- **For a private person** there is one screen, **Messages**: groups first, then "Your coaches" with each one's state. It is one shared component with two homes: the Messages tab of the customer area (section 41) for a customer, and the Chat entry in the main app for a member whose roles are all private. The plugin's own words name the sections.
- **For staff**, Chat gains a section under the team's own, named by the plugin (Learnco: "Learners"). A person's row carries a tag and the box says "To a learner". A private chat never looks like a team chat, because the cost of writing in the wrong one is high.
- **Group settings** are one page: who writes, the private people, who manages, the end date.
- **Arabic:** the word for each side comes from the plugin's translations. Whity is masculine, and an agent is مساعد.

*(22 December 2026, as built in step 6)*

- **The two sides have neutral words for now:** "Private chats", "People you can write to" and "Not your team". The SDK gives a plugin no way to name them yet; that is a small addition for a later minor.
- **A customer's calls go through the area's own address,** `/customer-area/{handle}/private-chats/…`, because their session can be in another workspace. It answers what `/me/private-chats/…` answers, for the people of that workspace only, and reaches no other route.
- **A member with a private role** has "Chat" in the main menu, at `/private-chats`. It is there only while they are on a list or have a chat.
- **Live updates:** a change is told to everybody in the chat, with the chat's number and nothing else. The staff's screens and a member's hear it; a customer area has no line of its own yet, so an open chat there asks every 10 seconds and the list every 30, while the page is on screen.
- **Reports** have a screen at `/private-chats/reports`, opened from the Inbox. It shows the kept messages, what can be done, and what was decided. Nothing on it leads into the chat. A report nobody can handle leads its owner to Roles.
- **Settings › Private chats** holds the switch and the limits. It shows only to those who may change settings, and only where a plugin supplies a list. It says how many people handle reports, and the switch waits until there are two. It also holds an optional contact outside the workspace, shown when nobody here can read a report.

## 13. Questions for the owner (all accepted as recommended, 22 December 2026)

1. **Do private people see each other's names?** Recommended: no list of names. When everyone writes, those who write show their name.
2. **Are private messages to staff on from the first day?** Recommended: yes, and each member of staff can turn them off for themselves.
3. **May an administrator read these chats?** Recommended: only what someone reports. Reading with a reason is for owners, off until switched on, and tells the chat's staff.
4. **How long are they kept?** Recommended: read-only 14 days after the list ends, readable for 12 months, then deleted.

## 14. Build plan

| Step | Holds | SDK | Migration |
| --- | --- | --- | --- |
| 1 Close team chat | `isStaff()`, `staff()`, #general, default channels and who is active leave private people out, for everyone. After PR #2978. Useful on its own | – | – |
| 2 Lists (WHIT-1741) | `PluginChatListsInterface`, `ChatLists`, `FakeChatLists`; the copy, the job, the nightly check; `PrivateChatRule` | 1.243 | 469 |
| 3 Groups (WHIT-1742) | `private_chats`; make a group from a list, who writes, pause, the settings and the workspace's limits, names hidden, no joined and left lines | – | 470 |
| 4 One to one (WHIT-1743) | Open, Reply privately, private messages on or off, usual hours, read-only when the list ends | – | 471 |
| 5 Safety (WHIT-1744) | Files, edit, delete, managers remove, stop, close, reports, `chat:moderate`, audit | – | 472 |
| 6 Screens (WHIT-1745) | Messages for private people in both homes, the staff section, settings; phone, Arabic, live updates | – | – |
| 7 Notifications (WHIT-1746) | A choice for each chat, pushes from a job, the summary, the daily email. Mentions wait: private chats don't have them yet | – | 480 |
| 8 End and keeping (WHIT-1747) | The two periods in Settings, deletion counted a week before, the person's own copy | – | 481 |
| Invitations (WHIT-1749) | Invite the people on a list who have no account (section 11); after step 4, used after step 5 | 1.246 | 475 |
| Words (WHIT-1745) | A plugin's own headings for "Private chats" and "People you can write to" (`PluginChatListLabelsInterface`); Whity's where it gives none or two plugins differ. Settings, roles and reports keep Whity's | 1.247 | – |
| Asking about a file (WHIT-1794) | A plugin can have its staff asked before a file goes to a list's people (`Chat\ChatListFileQuestion`), by the file's checksum. The box asks with "Remove" and "Attach anyway" and never refuses; a plugin that fails is logged and nothing is asked. Private people are not asked: the sentence would tell them what the file is | 1.250 | – |
| 9 Later | Live updates for private people's own pages, which ask every 10 seconds in a chat and every 30 for the list; drafts from AI apps; reading with a reason, after the lawyer's check | – | 1 |

Everything stays off and out of sight in a workspace where no plugin supplies a list. Steps 2 to 8 also stay behind the workspace switch, and no private person is let in before step 5. Step 6 can start beside step 4 on example data.

**Done when:** a learner reaches no team chat route, list or search; a class of 500 gets an announcement within a minute; a learner taken off a list can't read or write a minute later; nothing a connected app can call returns a word or a name from a private chat; and every screen is walked on a phone in Arabic.

## 15. Not in scope

- Private people chatting one to one with each other.
- Calls, voice messages and video from private people.
- A schedule that pauses groups by itself. A plugin can't be sure of an exam's hour, and a wrong pause is worse than a button.
- Guardians and other people around a private person.
