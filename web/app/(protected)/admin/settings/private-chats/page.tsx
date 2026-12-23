'use client';

/**
 * Settings › Private chats (WHIT-1745, design section 51 §9): the workspace's
 * switch and its limits for chats between the staff and the people they look
 * after. Turning them on needs two people who handle reports; the server
 * checks, and this page says what is missing before anybody tries.
 */

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { api } from '@/lib/api/client';
import { ForbiddenError } from '@/lib/forbidden';
import { useToast } from '@/lib/toast-context';
import { useFetch } from '@/hooks/useFetch';
import { AdminHeader } from '@/components/admin/admin-header';
import { AccessDenied } from '@/components/ui/access-denied';
import { Input } from '@/components/ui/input';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { AreaError, EmptyFirstTime } from '@whity/ui/page-states';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { SaveBar } from '@whity/ui/save-bar';
import { Switch } from '@whity/ui/switch';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';

type Settings = components['schemas']['PrivateChatSettings'];
type Change = components['schemas']['PrivateChatSettingsRequest'];
type SwitchKey = 'private_messages' | 'everyone_may_write' | 'may_reply_privately' | 'may_send_files' | 'may_show_names';

/** Two, so that a report about one of them has somebody to go to. */
const NEEDED = 2;
const LARGEST_MB = 10;

export default function PrivateChatsSettingsPage() {
  const t = useTranslation('admin');
  const { addToast } = useToast();
  const { data, loading, forbidden, refetch } = useFetch<Settings | 'none'>(async () => {
    const { data: body, response } = await api.GET('/api/v1/private-chats/settings');
    if (response.status === 403) throw new ForbiddenError();
    // No plugin here supplies a list of people.
    if (response.status === 404) return 'none';
    if (!response.ok || !body) throw new Error('failed');
    return body.data;
  }, []);
  const [draft, setDraft] = useState<Change>({});
  const [saving, setSaving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  // Somebody makes the time shorter: say how many chats that deletes, before they save.
  const months = draft.keep_months;
  const shorter = data && data !== 'none' && data.enabled && Number.isInteger(months) && months !== undefined && months >= 1 && months < data.keep_months ? months : null;
  const [wouldGo, setWouldGo] = useState<{ months: number; chats: number | null } | null>(null);
  useEffect(() => {
    if (shorter === null) return;
    let left = false;
    const show = (chats: number | null) => {
      if (!left) setWouldGo({ months: shorter, chats });
    };
    api
      .GET('/api/v1/private-chats/keeping', { params: { query: { keep_months: shorter } } })
      .then(({ data: body, response }) => show(response.ok && body ? body.data.chats : null))
      .catch(() => show(null));
    return () => {
      left = true;
    };
  }, [shorter]);

  if (forbidden) return <AccessDenied description={t('settings.privateChats.accessDenied', 'Ask a workspace admin to change private chats.')} />;
  if (loading) return <div className="h-64 animate-pulse rounded-lg bg-muted" aria-busy="true" />;
  const header = (
    <AdminHeader
      title={t('settings.privateChats.title', 'Private chats')}
      description={t('settings.privateChats.description', 'Chats between your staff and the people they look after. Your team’s own chats stay separate.')}
    />
  );
  if (!data) {
    return (
      <div>
        {header}
        <AreaError message={t('settings.privateChats.failed', 'The settings didn’t load. Check your connection and try again.')} retryLabel={t('settings.privateChats.retry', 'Try again')} onRetry={() => refetch()} />
      </div>
    );
  }
  if (data === 'none') {
    return (
      <div>
        {header}
        <EmptyFirstTime
          icon="comment"
          title={t('settings.privateChats.none', 'No plugin here uses private chats')}
          description={t('settings.privateChats.noneBody', 'A plugin says who may write to whom. Once one does, you choose here how it works.')}
        />
      </div>
    );
  }

  const current = { ...data, ...draft };
  const changed = (Object.keys(draft) as (keyof Change)[]).filter((key) => draft[key] !== data[key]);
  const update = (patch: Change) => setDraft((now) => ({ ...now, ...patch }));
  const missing = data.moderators < NEEDED;
  const size = current.file_max_mb;
  const badSize = !Number.isInteger(size) || size < 1 || size > LARGEST_MB;

  const periods = [
    { key: 'read_only_after_days', least: 0, most: 30, label: t('settings.privateChats.writeDays', 'Days people can still write after a list ends (0 to 30)') },
    { key: 'keep_months', least: 1, most: 24, label: t('settings.privateChats.keepMonths', 'Months they can read it after that (1 to 24)') },
  ] as const;
  const badPeriod = periods.some(({ key, least, most }) => !Number.isInteger(current[key]) || current[key] < least || current[key] > most);

  const choices: { key: SwitchKey; label: string; hint: string }[] = [
    {
      key: 'private_messages',
      label: t('settings.privateChats.direct', 'One to one chats'),
      hint: t('settings.privateChats.directHint', 'People write to the staff of their own lists, and those staff to them. Each member of staff can still say no.'),
    },
    {
      key: 'everyone_may_write',
      label: t('settings.privateChats.everyone', 'A group can be open for everyone to write'),
      hint: t('settings.privateChats.everyoneHint', 'New groups start with only the managers writing. They can open a group when this is on.'),
    },
    {
      key: 'may_reply_privately',
      label: t('settings.privateChats.reply', 'Answer a manager’s group message privately'),
      hint: t('settings.privateChats.replyHint', 'It opens a one to one chat with whoever wrote it.'),
    },
    {
      key: 'may_send_files',
      label: t('settings.privateChats.files', 'People can send photos and files'),
      hint: t('settings.privateChats.filesHint', 'Staff always can.'),
    },
    {
      key: 'may_show_names',
      label: t('settings.privateChats.names', 'A group can show who else is in it'),
      hint: t('settings.privateChats.namesHint', 'When this is off, people see the staff and how many others there are. A name shows only when its owner writes.'),
    },
  ];

  const save = async () => {
    if (badSize) {
      setProblem(t('settings.privateChats.fileSizeBad', 'Write a whole number from 1 to 10 for the largest file.'));
      return;
    }
    if (badPeriod) {
      setProblem(t('settings.privateChats.periodBad', 'Write whole numbers: 0 to 30 days, and 1 to 24 months.'));
      return;
    }
    if (current.may_invite && current.invite_role_id === null) {
      setProblem(t('settings.privateChats.needInviteRole', 'Choose the role that invited people get.'));
      return;
    }
    if (current.may_invite && !current.invite_any_address && (current.invite_domains ?? '').trim() === '') {
      setProblem(t('settings.privateChats.needInviteWhere', 'Write the domains to invite at, or choose any address.'));
      return;
    }
    setSaving(true);
    setProblem(null);
    const { error, response } = await api.PATCH('/api/v1/private-chats/settings', { body: Object.fromEntries(changed.map((key) => [key, draft[key]])) as Change });
    setSaving(false);
    if (response.ok) {
      setDraft({});
      refetch();
      addToast(t('settings.privateChats.saved', 'Private chats saved'), 'success');
      return;
    }
    setProblem(refused((error as { details?: { code?: string; max?: number } } | undefined)?.details));
  };
  // The server names the reason; its own sentence is English.
  const refused = (why: { code?: string; max?: number } | undefined): string => {
    const max = String(why?.max ?? '');
    switch (why?.code) {
      case 'moderators_missing':
        return t('settings.privateChats.needTwo', 'First let two people handle reported messages, in Roles. When a report is about one of them, the other handles it.');
      case 'customer_area_off':
        return t('settings.privateChats.needCustomerArea', 'First turn on the customer area in Settings. Invited people use it.');
      case 'invite_role_missing':
        return t('settings.privateChats.needInviteRole', 'Choose the role that invited people get.');
      case 'invite_role_unsafe':
        return t('settings.privateChats.badInviteRole', 'This role can’t be given to invited people any more. Choose another one.');
      case 'invite_domains_missing':
        return t('settings.privateChats.needInviteWhere', 'Write the domains to invite at, or choose any address.');
      case 'too_many_domains':
        return t('settings.privateChats.manyDomains', 'You can write up to {max} domains.', { max });
      case 'bad_domain':
        return t('settings.privateChats.badDomain', 'Write each domain like example.com, with a space between them.');
      case 'contact_too_long':
        return t('settings.privateChats.longContact', 'The outside contact is too long. It can have up to {max} characters.', { max });
      default:
        return t('settings.privateChats.saveFailed', 'The settings weren’t saved. Try again.');
    }
  };

  return (
    <div className="space-y-6 pb-24">
      {header}

      <Card>
        <CardHeader>
          <CardTitle>{t('settings.privateChats.onTitle', 'Private chats in this workspace')}</CardTitle>
          <CardDescription>{t('settings.privateChats.onBody', 'When this is off, nobody can open these chats, and nothing in them is deleted.')}</CardDescription>
        </CardHeader>
        <CardContent className="space-y-4 text-sm">
          <label className="flex min-h-10 items-center gap-3 max-sm:min-h-12">
            <Switch checked={current.enabled} disabled={!data.enabled && missing} onCheckedChange={(enabled) => update({ enabled })} data-testid="private-chats-enabled" />
            <span>{current.enabled ? t('settings.privateChats.on', 'On') : t('settings.privateChats.off', 'Off')}</span>
          </label>
          {data.enabled && missing && (
            <Alert variant="warning" data-testid="private-chats-few-handlers">
              <AlertDescription>
                {data.moderators === 0
                  ? t('settings.privateChats.noHandlers', 'Nobody handles reported messages now. Private chats stay on, and reports wait. Choose two people in Roles.')
                  : t('settings.privateChats.oneHandler', 'Only one person handles reported messages now. Private chats stay on, but nobody can read a report about that person. Choose one more in Roles.')}
              </AlertDescription>
            </Alert>
          )}
          <div className="flex flex-wrap items-center gap-3" data-testid="private-chats-moderators">
            <p className="min-w-60 flex-1 text-sm">
              {missing && !data.enabled
                ? t('settings.privateChats.moderatorsMissing', 'People who handle reported messages: {count}. You need two before you turn this on: when a report is about one of them, the other handles it.', {
                    count: String(data.moderators),
                  })
                : t('settings.privateChats.moderators', 'People who handle reported messages: {count}', { count: String(data.moderators) })}
            </p>
            <Button asChild variant="outline">
              <Link href="/admin/roles">{t('settings.privateChats.openRoles', 'Choose them in Roles')}</Link>
            </Button>
          </div>
          <p className="text-sm text-muted-foreground">{t('settings.privateChats.moderatorsHint', 'They read a reported message with up to five before it, and nothing else of the chat.')}</p>
          <div className="max-w-lg">
            <Input
              label={t('settings.privateChats.outside', 'Who to turn to outside this workspace (optional)')}
              dir="auto"
              maxLength={200}
              value={current.outside_contact ?? ''}
              onChange={(e) => update({ outside_contact: e.target.value === '' ? null : e.target.value })}
            />
            <p className="mt-1.5 text-sm text-muted-foreground">
              {t('settings.privateChats.outsideHint', 'An email address, a phone number or a sentence. People see it when nobody here can read their report, for example because it is about the only person who handles them.')}
            </p>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>{t('settings.privateChats.allowTitle', 'What is allowed')}</CardTitle>
          <CardDescription>{t('settings.privateChats.allowBody', 'What you turn off here is off in every group, whatever its own settings say.')}</CardDescription>
        </CardHeader>
        <CardContent className="space-y-3 text-sm">
          {choices.map(({ key, label, hint }) => (
            <label key={key} className="flex min-h-12 items-start gap-3">
              <Switch className="mt-0.5" checked={current[key]} onCheckedChange={(on) => update({ [key]: on })} data-testid={`private-chats-${key}`} />
              <span className="min-w-0">
                <span className="block">{label}</span>
                <span className="block text-sm text-muted-foreground">{hint}</span>
              </span>
            </label>
          ))}
          {current.may_send_files && (
            <div className="max-w-xs">
              <Input
                label={t('settings.privateChats.fileSize', 'Largest file, in MB (1 to 10)')}
                type="number"
                inputMode="numeric"
                min={1}
                max={LARGEST_MB}
                dir="ltr"
                aria-invalid={badSize}
                value={Number.isNaN(size) ? '' : String(size)}
                onChange={(e) => update({ file_max_mb: e.target.value === '' ? Number.NaN : Number(e.target.value) })}
              />
            </div>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>{t('settings.privateChats.makersTitle', 'Who makes groups')}</CardTitle>
        </CardHeader>
        <CardContent className="text-sm">
          <RadioGroup
            value={current.groups_by}
            onValueChange={(value) => update({ groups_by: value as Settings['groups_by'] })}
            aria-label={t('settings.privateChats.makersTitle', 'Who makes groups')}
            className="grid gap-1"
          >
            {(
              [
                ['managers', t('settings.privateChats.makersManagers', 'The managers of each list')],
                ['admins', t('settings.privateChats.makersAdmins', 'Only workspace administrators')],
              ] as const
            ).map(([value, label]) => (
              <label key={value} className="flex min-h-10 cursor-pointer items-center gap-3 max-sm:min-h-12">
                <RadioGroupItem value={value} />
                {label}
              </label>
            ))}
          </RadioGroup>
        </CardContent>
      </Card>

      <Card data-testid="private-chats-keeping">
        <CardHeader>
          <CardTitle>{t('settings.privateChats.keepTitle', 'When a list ends')}</CardTitle>
          <CardDescription>{t('settings.privateChats.keepBody', 'Its chats become read-only, and are deleted later with their files. People see the day. A chat with an open report stays until somebody decides it.')}</CardDescription>
        </CardHeader>
        <CardContent className="grid max-w-lg gap-4 text-sm">
          {periods.map(({ key, least, most, label }) => (
            <Input
              key={key}
              label={label}
              type="number"
              inputMode="numeric"
              min={least}
              max={most}
              dir="ltr"
              aria-invalid={!Number.isInteger(current[key]) || current[key] < least || current[key] > most}
              value={Number.isNaN(current[key]) ? '' : String(current[key])}
              onChange={(e) => update({ [key]: e.target.value === '' ? Number.NaN : Number(e.target.value) })}
            />
          ))}
          <div aria-live="polite">
            {shorter !== null && wouldGo?.months === shorter && wouldGo.chats !== 0 && (
              <Alert variant="warning" data-testid="private-chats-would-go">
                <AlertDescription>
                  {wouldGo.chats === null
                    ? t('settings.privateChats.wouldGoUnknown', 'A shorter time can delete chats a week from now. How many couldn’t be counted.')
                    : t('settings.privateChats.wouldGo', 'Chats this would delete a week from now, with their files: {count}', { count: wouldGo.chats })}
                </AlertDescription>
              </Alert>
            )}
          </div>
          <p className="text-sm text-muted-foreground">{t('settings.privateChats.keepHint', 'A deletion is written in the audit log a week before, with how many chats, messages and files it takes. Never who or what. Copies stay in backups until the backups run out.')}</p>
        </CardContent>
      </Card>

      {data.can_invite && (
        <Card data-testid="private-chats-invites">
          <CardHeader>
            <CardTitle>{t('settings.privateChats.inviteTitle', 'Invite the people on a list')}</CardTitle>
            <CardDescription>
              {t('settings.privateChats.inviteBody', 'The managers of a list can email its people an invitation to open an account. Nobody types an address: they come from the plugin. Everybody invited becomes a customer, never a member of staff.')}
            </CardDescription>
          </CardHeader>
          <CardContent className="space-y-4 text-sm">
            <label className="flex min-h-10 items-center gap-3 max-sm:min-h-12">
              <Switch checked={current.may_invite} onCheckedChange={(on) => update({ may_invite: on, ...(on && current.invite_role_id === null && data.invite_roles.length === 1 ? { invite_role_id: data.invite_roles[0].id } : {}) })} data-testid="private-chats-may_invite" />
              <span>{t('settings.privateChats.mayInvite', 'Managers may invite the people on their lists')}</span>
            </label>
            <p className="text-sm text-muted-foreground">{t('settings.privateChats.inviteWho', 'A manager also needs “Invite the people on a list” in one of their roles. Administrators have it, and give it to others in Roles.')}</p>
            {current.may_invite && (
              <>
                {data.invite_roles.length === 0 ? (
                  <p className="text-sm">{t('settings.privateChats.noInviteRole', 'There is no private role that is safe for customers yet. The plugin adds one, or you make one in Roles.')}</p>
                ) : (
                  <section className="grid grid-cols-1 gap-1">
                    <h3 className="font-medium">{t('settings.privateChats.inviteRole', 'The role they get')}</h3>
                    <RadioGroup
                      value={current.invite_role_id === null ? '' : String(current.invite_role_id)}
                      onValueChange={(value) => update({ invite_role_id: Number(value) })}
                      aria-label={t('settings.privateChats.inviteRole', 'The role they get')}
                      className="grid gap-1"
                    >
                      {data.invite_roles.map((role) => (
                        <label key={role.id} className="flex min-h-10 cursor-pointer items-center gap-3 max-sm:min-h-12">
                          <RadioGroupItem value={String(role.id)} />
                          <bdi>{role.name}</bdi>
                        </label>
                      ))}
                    </RadioGroup>
                  </section>
                )}
                <section className="grid grid-cols-1 gap-1">
                  <h3 className="font-medium">{t('settings.privateChats.inviteWhere', 'The addresses that may be invited')}</h3>
                  <RadioGroup
                    value={current.invite_any_address ? 'any' : 'domains'}
                    onValueChange={(value) => update({ invite_any_address: value === 'any' })}
                    aria-label={t('settings.privateChats.inviteWhere', 'The addresses that may be invited')}
                    className="grid grid-cols-1 gap-1"
                  >
                    <label className="flex min-h-10 cursor-pointer items-center gap-3 max-sm:min-h-12">
                      <RadioGroupItem value="domains" />
                      {t('settings.privateChats.inviteDomainsOnly', 'Only at the domains you write')}
                    </label>
                    {!current.invite_any_address && (
                      <div className="max-w-lg min-w-0 ps-8">
                        <Input
                          aria-label={t('settings.privateChats.inviteDomains', 'Domains')}
                          dir="ltr"
                          placeholder="example.com"
                          value={current.invite_domains ?? ''}
                          onChange={(e) => update({ invite_domains: e.target.value })}
                        />
                        <p className="mt-1.5 text-sm text-muted-foreground">{t('settings.privateChats.inviteDomainsHint', 'What comes after the @ in their addresses. With a space between them if there are several.')}</p>
                        {data.suggested_domain !== null && (current.invite_domains ?? '').trim() === '' && (
                          <Button variant="outline" className="mt-2" onClick={() => update({ invite_domains: data.suggested_domain ?? '' })}>
                            {t('settings.privateChats.inviteDomainUse', 'Use yours:')} <bdi dir="ltr">{data.suggested_domain}</bdi>
                          </Button>
                        )}
                      </div>
                    )}
                    <label className="flex min-h-10 cursor-pointer items-start gap-3 py-2 max-sm:min-h-12">
                      <RadioGroupItem value="any" className="mt-0.5" />
                      <span className="grid gap-0.5">
                        <span>{t('settings.privateChats.inviteAny', 'Any address')}</span>
                        <span className="text-sm text-muted-foreground">
                          {t('settings.privateChats.inviteAnyHint', 'Also personal ones, such as at gmail.com. If an address on the list is wrong, a stranger can open the account and read the group.')}
                        </span>
                      </span>
                    </label>
                  </RadioGroup>
                </section>
              </>
            )}
            <WaitingInvites />
          </CardContent>
        </Card>
      )}

      {problem !== null && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}

      <SaveBar
        dirty={changed.length > 0}
        summary={t('settings.privateChats.changed', 'Private chats changed')}
        discardLabel={t('settings.privateChats.discard', 'Discard')}
        saveLabel={t('settings.privateChats.save', 'Save changes')}
        saving={saving}
        onDiscard={() => {
          setDraft({});
          setProblem(null);
        }}
        onSave={() => void save()}
      />
    </div>
  );
}

type Waiting = components['schemas']['PrivateChatInvitesWaitingResponse']['data'];

/** The invitations that wait in the whole workspace, and the button that stops them. */
function WaitingInvites() {
  const t = useTranslation('admin');
  const { addToast } = useToast();
  const { dateTime } = useDateDisplay();
  const [asking, setAsking] = useState(false);
  const { data, refetch } = useFetch<Waiting>(async () => {
    const { data: body, response } = await api.GET('/api/v1/private-chats/invitations');
    if (!response.ok || !body) throw new Error('failed');
    return body.data;
  }, []);
  if (!data || data.waiting === 0) return null;
  const stop = async () => {
    const { data: body, response } = await api.DELETE('/api/v1/private-chats/invitations');
    if (!response.ok || !body) {
      addToast(t('settings.privateChats.stopFailed', 'The invitations weren’t stopped. Try again.'), 'error');
      return;
    }
    setAsking(false);
    refetch();
    addToast(t('settings.privateChats.stopped', 'Invitations stopped: {count}', { count: String(body.data.stopped) }), 'success');
  };
  return (
    <div className="flex flex-wrap items-center justify-between gap-3 rounded-card border border-border p-4" data-testid="private-chats-waiting">
      <p className="min-w-60 flex-1 text-sm">
        {data.next_at
          ? t('settings.privateChats.waitingUntil', 'Invitations waiting to go: {count}. Today’s limit is reached; the next goes after {time}.', { count: String(data.waiting), time: dateTime(data.next_at) ?? '' })
          : t('settings.privateChats.waiting', 'Invitations waiting to go: {count}. A few go every minute.', { count: String(data.waiting) })}
      </p>
      <Button variant="outline" onClick={() => setAsking(true)}>
        {t('settings.privateChats.stop', 'Stop them')}
      </Button>
      <ConfirmAction
        open={asking}
        onOpenChange={setAsking}
        title={t('settings.privateChats.stopTitle', 'Stop the invitations that wait?')}
        description={t('settings.privateChats.stopBody', 'What has gone out stays, and its links keep working. The managers can ask again.')}
        confirmLabel={t('settings.privateChats.stop', 'Stop them')}
        cancelLabel={t('settings.privateChats.stopCancel', 'Cancel')}
        onConfirm={stop}
      />
    </div>
  );
}
