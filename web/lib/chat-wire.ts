/**
 * Team chat (CH.1, CH.2): the wire shapes of `/api/v1/chat/…`.
 */

export interface ChatPerson {
  id: number;
  name: string;
}

export type ChatMode = 'off' | 'ask' | 'allowed';
export type ChatReads = 'now' | 'week' | 'all';

export interface ChatLink {
  type: 'board' | 'meeting' | 'record';
  id: string;
  label: string;
}

export interface ChatPersonMember {
  member_id: number;
  type: 'person';
  profile_id: number;
  name: string;
  added_by: ChatPerson | null;
  joined_at: string | null;
}

export interface ChatAgentMember {
  member_id: number;
  type: 'agent';
  agent_id: number;
  name: string;
  name_ar: string;
  role: string;
  role_ar: string;
  works_for: ChatPerson;
  reads: ChatReads;
  reads_from: string | null;
  actions: Record<string, ChatMode>;
  added_by: ChatPerson | null;
  joined_at: string | null;
}

export type ChatMember = ChatPersonMember | ChatAgentMember;

export interface ChatAuthor {
  /** `bot`: another program, through the channel's webhook (WHIT-1501). */
  type: 'person' | 'agent' | 'bot';
  profile_id?: number;
  agent_id?: number;
  name: string;
  works_for?: ChatPerson;
}

/** Another program that posts to a channel. */
export interface ChatWebhook {
  id: number;
  name: string;
  prefix: string;
  made_by: ChatPerson | null;
  last_used_at: string | null;
  created_at: string;
}

/** A Whity event a channel can post (WHIT-1504), such as `deal.won`. */
export interface ChatChannelEvent {
  name: string;
  group: 'sales' | 'money' | 'stock';
  on: boolean;
}

export interface ChatWebhookMade {
  id: number;
  name: string;
  /** Only ever in this answer. */
  address: string;
}

export interface ChatMention {
  /** `channel`: a link to a channel, written with #. */
  type: 'person' | 'agent' | 'everyone' | 'channel';
  id: number;
  name: string;
}

export interface ChatProposal {
  id: number;
  tool: string;
  summary: string;
  /** Its name in both languages; null for a tool no longer offered. */
  toolInfo: { plainName: string; plainNameAr: string | null } | null;
  status: string;
  waiting_for: ChatPerson;
  can_decide: boolean;
  expires_at: string | null;
  decided_at: string | null;
  /** Null while it waits, and when nobody decided in time. */
  decided_by: ChatPerson | null;
}

export interface ChatEvent {
  event:
    | 'created'
    | 'renamed'
    | 'linked'
    | 'unlinked'
    | 'person_added'
    | 'person_removed'
    | 'left'
    | 'joined'
    | 'agent_added'
    | 'agent_removed'
    | 'topic'
    | 'made_private'
    | 'posting'
    | 'archived'
    | 'unarchived'
    | 'webhook_added'
    | 'news_changed'
    // A conversation on a thing (MK10): people from outside the workspace.
    | 'guest_joined'
    | 'guest_left'
    | 'closed';
  /** It happened in a channel (WHIT-1496). */
  channel?: boolean;
  topic?: string;
  posting?: 'all' | 'managers';
  /** For guest_joined and guest_left: who, their role and the workspace they work for (null for a customer). */
  by?: ChatPerson & { role?: 'customer' | 'vendor' | 'mover' | 'platform'; workspace?: string | null };
  person?: ChatPerson;
  agent?: { id: number; name: string; name_ar?: string };
  works_for?: ChatPerson;
  reads?: ChatReads;
  actions?: Record<string, ChatMode>;
  title?: string;
  link?: ChatLink | null;
}

export interface ChatMessage {
  id: number;
  chat_id: number;
  kind: 'message' | 'system' | 'line' | 'proposal';
  body: string;
  author: ChatAuthor | null;
  mentions: ChatMention[];
  status: 'posted' | 'held' | 'declined';
  waiting_for: ChatPerson | null;
  can_decide: boolean;
  proposal: ChatProposal | null;
  event: ChatEvent | null;
  created_at: string | null;
  // UC.6–UC.12 (WHIT-1094)
  reply_to: ChatQuote | null;
  thread_root_id: number | null;
  in_chat: boolean;
  thread: { count: number; last_at: string | null; people: string[] } | null;
  reactions: ChatReaction[];
  attachments: ChatAttachment[];
  block: ChatBlock | null;
  /** What its first link is about (WHIT-1502). */
  preview?: ChatPreview | null;
  /** The Whity event it says happened (WHIT-1504); `messageWords` has its words. */
  posted?: string | null;
  /** Forwarded from another chat: who wrote it there. */
  forwarded_from?: string | null;
  pinned: boolean;
  edited: boolean;
  deleted: boolean;
  can_edit: boolean;
  can_delete: boolean;
  /** On your own messages: the id this browser sent it with. */
  client_id?: string | null;
}

/** The kinds of Whity record a link in Chat shows as a card. */
export type ChatRecordKind = 'document' | 'meeting' | 'contact' | 'deal' | 'lead' | 'quote' | 'proposal' | 'invoice' | 'bill' | 'item' | 'purchase_order';

/** `seen: false`: gone, or not for this person; nothing more is said then. */
export type ChatRecordPreview = { type: 'record'; record: ChatRecordKind; id: number; href: string; can_remove: boolean } & (
  | { seen: false }
  | {
      seen: true;
      title: string;
      number: string | null;
      who: string | null;
      status: string | null;
      overdue: boolean;
      amount_minor: number | null;
      currency: string | null;
      at: string | null;
    }
);

/** What the first link of a message is about (WHIT-1502). */
export type ChatPreview =
  | { type: 'waiting'; can_remove: boolean }
  | { type: 'link'; url: string; title: string; site: string; picture: string | null; can_remove: boolean }
  | ChatRecordPreview;

/** The message a reply answers, quoted above it. */
export interface ChatQuote {
  id: number;
  author_name: string;
  body: string;
  posted?: string | null;
  deleted: boolean;
}

/** A poll inside a message (UC.5): live counts, and whether the reader voted. */
export interface ChatPollBlock {
  type: 'poll';
  question: string;
  multiple: boolean;
  closes_at: string | null;
  closed: boolean;
  voters: number;
  options: { text: string; votes: number; mine: boolean; people: string[] }[];
}

/** A Whity record inside a message (UC.5), with its status as it is now. */
export interface ChatRecordBlock {
  type: 'record';
  record: 'booking' | 'document';
  id: number;
  missing?: boolean;
  title: string;
  status: string;
  href: string;
  starts_at?: string | null;
  ends_at?: string | null;
  with?: string | null;
  number?: string | null;
  kind?: string | null;
  created_at?: string | null;
}

export type ChatBlock = ChatPollBlock | ChatRecordBlock;

/** A photo, video, file or voice message on a message (UC.10). */
export interface ChatAttachment {
  id: number;
  kind: 'image' | 'video' | 'file' | 'voice';
  content_type: string;
  byte_size: number;
  filename: string | null;
  width: number | null;
  height: number | null;
  duration_ms: number | null;
  transcript: string | null;
  message_id: number | null;
  url: string;
}

export interface ChatReaction {
  emoji: string;
  count: number;
  mine: boolean;
  people: string[];
}

export interface ChatReadMark {
  member_id: number;
  profile_id: number;
  name: string;
  last_read_message_id: number;
}

/** What an open chat polls for (`GET /api/v1/chat/chats/{id}/state`). */
export interface ChatState {
  messages: ChatMessage[];
  changed: ChatMessage[];
  read_marks: ChatReadMark[];
  typing: string[];
  pinned: ChatMessage[];
  now: string | null;
}

export type ChatLayout = 'bubbles' | 'rows';
/** What a person chose; `auto` is rows in channels and bubbles elsewhere (WC.4). */
export type ChatLayoutChoice = ChatLayout | 'auto';

/** The list's sections, in their usual order (design section 47 §5). */
export const CHAT_SECTIONS = ['starred', 'channels', 'direct', 'customers', 'agents'] as const;
export type ChatSection = (typeof CHAT_SECTIONS)[number];
export interface ChatSections {
  order: ChatSection[];
  folded: ChatSection[];
}

/** What a channel is, and what the reader may do in it (WHIT-1496). */
export interface ChatChannelInfo {
  topic: string;
  visibility: 'public' | 'private';
  posting: 'all' | 'managers';
  /** The channel everyone who works here is in. */
  general: boolean;
  /** New people are added to it. */
  default: boolean;
  archived: boolean;
  joined: boolean;
  can_post: boolean;
  /** Its maker, and the admins. */
  can_manage: boolean;
  can_administer: boolean;
}

/** `GET /api/v1/chat/channels`: every channel this person can see. */
export interface ChatChannelList {
  data: {
    id: number;
    name: string;
    topic: string;
    visibility: 'public' | 'private';
    general: boolean;
    default: boolean;
    archived: boolean;
    joined: boolean;
    people_count: number;
  }[];
  can_create: boolean;
  can_administer: boolean;
  admins_only: boolean;
  link_previews: boolean;
}

export interface ChatSummary {
  id: number;
  type: 'group' | 'direct' | 'channel';
  title: string;
  with: ChatMember | null;
  people_count: number;
  agents_count: number;
  link: ChatLink | null;
  /** Set on a channel. */
  channel_info?: ChatChannelInfo | null;
  unread: number;
  last_message: ChatMessage | null;
  last_message_at: string | null;
  created_at: string | null;
}

export interface ChatDetail extends Omit<ChatSummary, 'unread' | 'last_message'> {
  members: ChatMember[];
  messages: ChatMessage[];
  has_earlier: boolean;
  /** Null while reading a public channel without having joined it. */
  my_member_id: number | null;
  last_read_message_id: number;
}

export interface ChatDirectory {
  people: { type: 'person'; id: number; name: string }[];
  agents: {
    type: 'agent';
    id: number;
    name: string;
    name_ar: string;
    role: string;
    role_ar: string;
  }[];
}

/**
 * One chat (UC.1, WHIT-1093): an item of the one Chat list, `GET /api/v1/chat/inbox`.
 * A team chat carries the {@link ChatSummary} fields; a customer conversation
 * its channel, status, contact and assignee. Both kinds share the
 * conversation id, so `/chat?c=<id>` opens either.
 */
export interface CustomerLastMessage {
  from: 'customer' | 'team';
  body: string;
  by_agent: boolean;
  author: ChatPerson | null;
}

export interface CustomerChatItem {
  id: number;
  kind: 'customer';
  type: 'customer';
  title: string | null;
  channel: string;
  status: 'open' | 'pending' | 'closed';
  subject: string | null;
  contact: { name: string | null; address: string };
  customer: ChatPerson | null;
  assignee: ChatPerson | null;
  waiting_since: string | null;
  unread: number;
  pinned: boolean;
  muted?: boolean;
  notify?: ChatNotify;
  last_message: CustomerLastMessage | null;
  last_message_at: string | null;
  created_at: string | null;
}

export type TeamChatItem = ChatSummary & { kind: 'team'; pinned: boolean; muted?: boolean; notify?: ChatNotify };

/** What a person hears from a chat (WHIT-1499); `muted` is anything less than all. */
export type ChatNotify = 'all' | 'mentions' | 'nothing';

/** What a person says they are doing, and that they are away (WHIT-1499). */
export interface ChatStatus {
  profile_id: number;
  emoji: string | null;
  text: string | null;
  until: string | null;
  paused: boolean;
  away: { back_on: string; message: string | null } | null;
}

/** A block the team sent a customer (UC.5): the customer got words and the link. */
export type CustomerBlock =
  | { type: 'booking_times'; service: { id: number; name: string; minutes: number }; times: string[]; time_zone?: string; url: string }
  | { type: 'form'; form: { id: number; title: string }; url: string }
  | { type: 'payment'; description: string; amount: string; currency: string; url: string; reference: string | null };

/** What a customer chat's + can send in this workspace. */
export interface CustomerBlockOptions {
  booking_page: boolean;
  /** The calendar's zone: times are picked and shown in it, as the customer's text has them. */
  time_zone: string;
  services: { id: number; name: string; minutes: number }[];
  forms: { id: number; title: string }[];
}

/** A number or address the workspace blocked (UC.12). */
export interface ChatBlockedSender {
  id: number;
  channel: string;
  address: string;
  name: string | null;
  reported_spam: boolean;
  blocked_by: string | null;
  created_at: string | null;
}

/** A bot set by the workspace (UC.4). */
export interface ChatBot {
  kind: 'away' | 'welcome' | 'handover';
  enabled: boolean;
  settings: Record<string, unknown>;
}

export type ChatInboxItem = TeamChatItem | CustomerChatItem;

export interface ChatInbox {
  data: ChatInboxItem[];
  /** Whether customer conversations are in the list (messages.read). */
  customers: boolean;
  /** Followed threads with new replies. */
  threads?: { unread: number };
  later?: ChatLaterSummary;
}

/** What the list needs to know of what was put off (WHIT-1500). */
export interface ChatLaterSummary {
  /** Reminders that came and are not done. */
  due: number;
  /** Messages to send later that could not be sent. */
  not_sent: number;
  saved: { message_id: number; remind_at: string | null }[];
  drafts: ChatDraftKept[];
}

/** A draft as the server keeps it, for every device. */
export interface ChatDraftKept {
  chat_id: number;
  thread_root: number | null;
  body: string;
  mentions: ChatMention[];
  updated_at: string;
  /** In the Later view. */
  chat?: ChatPlaceName;
}

export interface ChatPlaceName {
  id: number;
  type: string;
  title: string;
}

/** A message saved for later, with a reminder still to come or one that came. */
export interface ChatSaved {
  message: ChatMessage;
  chat: ChatPlaceName;
  remind_at: string | null;
  reminded_at: string | null;
  saved_at: string;
}

export interface ChatScheduled {
  id: number;
  chat_id: number;
  thread_root: number | null;
  body: string;
  files: number;
  send_at: string;
  /** Why it could not be sent; null while it waits. */
  not_sent: string | null;
  chat: ChatPlaceName;
}

/** A reminder in the person's own words (`/remind`, WHIT-1503). */
export interface ChatReminder {
  id: number;
  body: string;
  /** Where it was written; null when they are no longer in that chat. */
  chat: ChatPlaceName | null;
  remind_at: string | null;
  reminded_at: string | null;
}

/** A command a plugin adds to the message box (WHIT-1503). */
export interface ChatPluginCommand {
  name: string;
  plugin: { en: string; ar: string };
  description: { en: string; ar: string };
  hint: { en: string; ar: string } | null;
  route: string;
}

export interface ChatCommandAnswer {
  text: string;
  /** The person may send it to the chat. */
  share: boolean;
}

export interface ChatLater {
  reminders: ChatReminder[];
  saved: ChatSaved[];
  scheduled: ChatScheduled[];
  drafts: ChatDraftKept[];
}

/** A message found by searching every chat (WHIT-1498). */
export interface ChatFound {
  id: number;
  thread_root_id: number | null;
  chat: { id: number; kind: 'team' | 'customer'; type?: string | null; title: string };
  author: { name: string; agent: boolean };
  body: string;
  posted?: string | null;
  /** Each file's name, or what a voice message says. */
  files: { kind: string; text: string }[];
  created_at: string;
}

export interface ChatFoundPage {
  data: ChatFound[];
  /** The words that were looked for, without `from:`, `in:` and the rest. */
  words: string[];
  more: boolean;
}

/** A thread the person follows, with its last replies. */
export interface ChatFollowedThread {
  root: ChatMessage;
  latest: ChatMessage[];
  unread: number;
  /** Asks for the threads after this one. */
  cursor: number;
  chat: { id: number; type: string; title: string };
}
