/**
 * Private chats between a workspace's staff and the private people they look
 * after (WHIT-1745, design section 51). The same calls have two addresses: of
 * the session's workspace, and inside a customer area, whose workspace is the
 * one of the handle.
 */

import type { components } from '@whity/api-client';
import { apiFetch } from '@/lib/api/client';
import { ChatError } from '@/components/chat/chat-api';

type Schemas = components['schemas'];
export type PrivateName = Schemas['PrivateChatName'];
export type PrivateGroup = Schemas['PrivateChat'];
export type PrivateGroupDetail = Schemas['PrivateChatDetail'];
export type PrivateDirect = Schemas['PrivateDirect'];
export type PrivateDirectDetail = Schemas['PrivateDirectDetail'];
export type NotifyLevel = Schemas['PrivateChatNotify']['level'];
export type PrivateContacts = Schemas['PrivateChatContactsResponse']['data'];
export type PrivateStaff = PrivateContacts['staff'][number];
export type PrivatePerson = Schemas['PrivateChatPeopleResponse']['data'][number];
export type PrivatePreferences = Schemas['PrivateChatPreferences'];
export type PrivateFile = Schemas['PrivateChatFile'];
export type UploadedFile = Schemas['PrivateChatFileResponse']['data'];
export type PrivateLists = Schemas['PrivateChatListResponse']['data'];
export type PrivateChatChange = Schemas['PrivateChatChangeRequest'];
export type ReportReason = Schemas['PrivateChatReportRequest']['reason'];
export type PrivateReport = Schemas['PrivateChatReport'];
export type PrivateReportDetail = Schemas['PrivateChatReportDetail'];
export type ReportAction = Schemas['PrivateChatDecideRequest']['actions'][number];
export type PrivateInvites = Schemas['PrivateChatInvitesResponse']['data'];
export type InviteWho = Schemas['PrivateChatInviteRequest']['who'];
export type StopFor = Schemas['PrivateChatStopRequest']['for'];
/** A message of a group or of a one to one chat: each has a few things the other lacks. */
export type PrivateMessage = Omit<Schemas['PrivateChatMessage'], 'kind' | 'event' | 'author' | 'seen_by'> &
  Partial<Pick<Schemas['PrivateChatMessage'], 'kind' | 'event' | 'seen_by'>> & {
    author: { profile_id?: number | null; name?: string | null; role?: string } | null;
    quote?: { id?: number; chat_id?: number; body?: string } | null;
  };
/** Whether anybody here could read a report, and who outside to turn to if not. */
export type WhoHandles = Schemas['PrivateChatWhoHandlesResponse']['data'];
export type PrivateRow = PrivateGroup | PrivateDirect;
export type PrivateDetail = PrivateGroupDetail | PrivateDirectDetail;

/** Where a row of the Inbox about a report leads; null for any other row. */
export function privateReportInboxHref(item: { resource_type: string | null; resource_id: string | null }): string | null {
  if (item.resource_type === 'private_chat_report' && item.resource_id) return `/private-chats/reports?r=${encodeURIComponent(item.resource_id)}`;
  // Too few people handle reports: an owner chooses one more; the one who is left sees what waits.
  if (item.resource_type === 'private_chat_few_handlers') return item.resource_id === 'roles' ? '/admin/roles' : '/private-chats/reports';
  // Nobody can handle it: the answer is one more person who may, given in Roles.
  return item.resource_type === 'private_chat_report_for_nobody' ? '/admin/roles' : null;
}

export const SESSION_BASE = '/api/v1/me/private-chats';
export const areaBase = (handle: string) => `/api/v1/customer-area/${handle}/private-chats`;

/** The messages the server sends at once. */
export const PAGE = 50;

/** One to one chats live under /direct; groups don't. */
const at = (type: PrivateRow['type'], id: number) => (type === 'direct' ? `/direct/${id}` : `/${id}`);

export function privateChatApi(base: string) {
  const call = async <T>(path: string, method = 'GET', body?: unknown): Promise<T> => {
    let response: Response;
    try {
      response = await apiFetch(base + path, {
        method,
        ...(body instanceof FormData ? { body } : body === undefined ? {} : { headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }),
      });
    } catch {
      throw new ChatError('', 0);
    }
    const answer = (await response.json().catch(() => null)) as { data?: T; error?: string; details?: { code?: string; max?: number } } | null;
    if (!response.ok) {
      // Its sentence is English; the page has its own words for the reason (`privateErrorText`).
      throw new ChatError(response.status < 500 && typeof answer?.error === 'string' ? answer.error : '', response.status, answer?.details);
    }
    return answer?.data as T;
  };
  type Kind = PrivateRow['type'];

  return {
    base,
    lists: () => call<PrivateLists>(''),
    directs: () => call<PrivateDirect[]>('/direct'),
    contacts: () => call<PrivateContacts>('/contacts'),
    peopleOn: (listId: number) => call<{ profile_id: number; name: string }[]>(`/contacts/${listId}`),
    makeGroup: (type: string, id: string) => call<{ id: number }>('', 'POST', { type, id }),
    openDirect: (profileId: number) => call<PrivateDirectDetail>('/direct', 'POST', { with: profileId }),
    detail: (type: Kind, id: number) => call<PrivateDetail>(at(type, id)),
    people: (id: number) => call<PrivatePerson[]>(`/${id}/people`),
    change: (id: number, change: PrivateChatChange) => call<PrivateGroupDetail>(`/${id}`, 'PATCH', change),
    invites: (id: number) => call<PrivateInvites>(`/${id}/invitations`),
    invite: (id: number, who: InviteWho, count: number) => call<PrivateInvites>(`/${id}/invitations`, 'POST', { who, count }),
    stop: (id: number, profileId: number, how: StopFor) => call<unknown>(`/${id}/stopped`, 'POST', { profile_id: profileId, for: how }),
    unstop: (id: number, profileId: number) => call<unknown>(`/${id}/stopped/${profileId}`, 'DELETE'),
    close: (id: number, closed: boolean) => call<unknown>(`/direct/${id}/closed`, closed ? 'PUT' : 'DELETE'),
    messages: (type: Kind, id: number, before?: number) => call<PrivateMessage[]>(`${at(type, id)}/messages${before === undefined ? '' : `?before=${before}`}`),
    send: (type: Kind, id: number, message: { body: string; client_id: string; files: number[]; quote_message_id?: number }) =>
      call<PrivateMessage>(`${at(type, id)}/messages`, 'POST', message),
    edit: (type: Kind, id: number, messageId: number, body: string) => call<PrivateMessage>(`${at(type, id)}/messages/${messageId}`, 'PATCH', { body }),
    remove: (type: Kind, id: number, messageId: number) => call<unknown>(`${at(type, id)}/messages/${messageId}`, 'DELETE'),
    report: (type: Kind, id: number, messageId: number, reason: ReportReason, note: string) =>
      call<unknown>(`${at(type, id)}/messages/${messageId}/report`, 'POST', { reason, ...(note === '' ? {} : { note }) }),
    whoHandles: (type: Kind, id: number, messageId: number) => call<WhoHandles>(`${at(type, id)}/messages/${messageId}/report`),
    myReports: () => call<{ message_id: number; chat_id: number; handled: boolean }[]>('/reports'),
    reports: (handledToo: boolean) => call<PrivateReport[]>(`/reports/to-decide${handledToo ? '?decided=1' : ''}`),
    reportDetail: (id: number) => call<PrivateReportDetail>(`/reports/${id}`),
    decide: (id: number, actions: ReportAction[], stopFor?: StopFor) => call<PrivateReportDetail>(`/reports/${id}/decide`, 'POST', { actions, ...(stopFor === undefined ? {} : { stop_for: stopFor }) }),
    openAfterReport: (id: number) => call<PrivateReportDetail>(`/reports/${id}/open-again`, 'POST'),
    reportFileUrl: (id: number, fileId: number) => `${base}/reports/${id}/files/${fileId}`,
    notify: (type: Kind, id: number, level: NotifyLevel) => call<unknown>(`${at(type, id)}/notify`, 'PATCH', { level }),
    read: (type: Kind, id: number, messageId: number) => call<unknown>(`${at(type, id)}/read`, 'POST', { message_id: messageId }),
    upload: (type: Kind, id: number, file: File) => {
      const form = new FormData();
      form.append('file', file, file.name);
      return call<UploadedFile>(`${at(type, id)}/files`, 'POST', form);
    },
    fileUrl: (type: Kind, id: number, fileId: number) => `${base}${at(type, id)}/files/${fileId}`,
    preferences: () => call<PrivatePreferences>('/preferences'),
    savePreferences: (change: Partial<Omit<PrivatePreferences, 'allowed'>>) => call<PrivatePreferences>('/preferences', 'PATCH', change),
  };
}

export type PrivateChatApi = ReturnType<typeof privateChatApi>;
