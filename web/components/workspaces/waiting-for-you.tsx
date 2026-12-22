'use client';

/**
 * What waits for the person's answer, on top of My workspaces (WHIT-1365):
 * ownership offers (MW.2) and invitations to join (MW.8). An invitation is here
 * only when it was sent to an address the account has confirmed; the server
 * decides that.
 */

import { useState } from 'react';
import Link from 'next/link';
import { api } from '@/lib/api/client';
import { useAuth } from '@/lib/auth-context';
import { useToast } from '@/lib/toast-context';
import { forgetWaiting, refusalCode, type MyWorkspaces, type WaitingInvitation } from '@/lib/workspaces/my-workspaces';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@whity/ui/card';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { TenantLogo } from '@whity/ui/tenant-logo';
import { useRoleWords } from '@/hooks/useRoleWords';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';

export function WaitingForYou({
  offers,
  invitations,
  onAnswered,
}: Pick<MyWorkspaces, 'offers' | 'invitations'> & { onAnswered: () => void }) {
  const t = useTranslation('common');
  const dates = useDateDisplay();
  const language = useLanguageCode();
  const roleWords = useRoleWords();
  const { sessionChanged } = useAuth();
  const { addToast } = useToast();
  const [busy, setBusy] = useState<number | null>(null);
  const [declining, setDeclining] = useState<WaitingInvitation | null>(null);

  if (offers.length + invitations.length === 0) return null;

  const named = (waiting: { workspace_name: string; workspace_names?: Record<string, string> }): string =>
    (language ? waiting.workspace_names?.[language] : undefined) ?? waiting.workspace_name;

  const until = (expiresAt: string): string | null => {
    const date = dates.date(expiresAt);
    return date ? t('myWorkspaces.waiting.until', 'Open until {date}', { date }) : null;
  };

  const problem = (code: string | undefined): string => {
    switch (code) {
      case 'suspended':
        return t('myWorkspaces.invitation.suspended', 'Your access to that workspace is suspended. Ask one of its admins.');
      case 'seat_limit':
        return t('myWorkspaces.invitation.seatLimit', 'That workspace has no staff place left. Ask one of its admins to make room, then accept.');
      case 'invitation_gone':
        return t('myWorkspaces.invitation.gone', 'That invitation is no longer open. Ask them to invite you again.');
      default:
        return t('myWorkspaces.error.generic', 'That didn’t work. Nothing changed. Try again in a minute.');
    }
  };

  const answer = async (invitation: WaitingInvitation, accept: boolean) => {
    setBusy(invitation.id);
    const params = { params: { path: { id: invitation.id } } };
    try {
      const { error, response } = accept
        ? await api.POST('/api/v1/me/workspaces/invitations/{id}/accept', params)
        : await api.POST('/api/v1/me/workspaces/invitations/{id}/decline', params);
      if (!response.ok) {
        addToast(problem(refusalCode(error)), 'error');
      } else {
        addToast(
          accept
            ? t('myWorkspaces.invitation.joined', 'You joined {workspace}.', { workspace: named(invitation) })
            : t('myWorkspaces.invitation.declined', 'You declined the invitation to {workspace}.', {
                workspace: named(invitation),
              }),
          'success',
        );
        // The switcher and the other tabs get the new workspace; this page stays.
        if (accept) await sessionChanged({ here: false });
      }
      forgetWaiting();
      onAnswered();
    } catch {
      addToast(problem(undefined), 'error');
    } finally {
      setBusy(null);
    }
  };

  const invitedBy = (invitation: WaitingInvitation): string => {
    const values = {
      name: invitation.inviter_name ?? '',
      workspace: named(invitation),
      role: invitation.role_name === null ? '' : roleWords(invitation.role_name),
    };
    const asRole = invitation.kind !== 'customer' && invitation.role_name !== null;
    if (invitation.inviter_name === null) {
      return asRole
        ? t('myWorkspaces.invitation.role', 'You’re invited to {workspace} as {role}', values)
        : t('myWorkspaces.invitation.plain', 'You’re invited to {workspace}', values);
    }
    return asRole
      ? t('myWorkspaces.invitation.byRole', '{name} invited you to {workspace} as {role}', values)
      : t('myWorkspaces.invitation.by', '{name} invited you to {workspace}', values);
  };

  return (
    <Card data-testid="my-workspaces-waiting">
      <CardHeader>
        <CardTitle>{t('myWorkspaces.waiting.title', 'Waiting for you')}</CardTitle>
      </CardHeader>
      <CardContent>
        <ul className="divide-y divide-border">
          {offers.map((offer) => (
            <li key={`offer-${offer.id}`} className="flex min-h-12 flex-wrap items-center gap-3 py-3">
              <TenantLogo name={named(offer)} size={32} showName={false} />
              <div className="min-w-0 flex-1 basis-48">
                <p className="font-medium text-foreground">
                  {offer.kind === 'transfer'
                    ? t('myWorkspaces.offer.transfer', '{name} wants to hand over {workspace} to you', {
                        name: offer.from.name,
                        workspace: named(offer),
                      })
                    : t('myWorkspaces.offer.coOwner', '{name} wants you as a co-owner of {workspace}', {
                        name: offer.from.name,
                        workspace: named(offer),
                      })}
                </p>
                <p className="text-sm text-muted-foreground">{until(offer.expires_at)}</p>
              </div>
              <Button asChild variant="outline">
                <Link href={`/ownership-offers/${offer.id}`}>{t('myWorkspaces.offer.review', 'Review')}</Link>
              </Button>
            </li>
          ))}
          {invitations.map((invitation) => (
            <li key={`invitation-${invitation.id}`} className="flex min-h-12 flex-wrap items-center gap-3 py-3">
              <TenantLogo name={named(invitation)} size={32} showName={false} />
              <div className="min-w-0 flex-1 basis-48">
                <p className="font-medium text-foreground">{invitedBy(invitation)}</p>
                <p className="text-sm break-words text-muted-foreground">
                  {t('myWorkspaces.invitation.sentTo', 'Sent to {email}', { email: invitation.email })}
                  {until(invitation.expires_at) && ` · ${until(invitation.expires_at)}`}
                </p>
              </div>
              <div className="flex gap-2">
                <Button variant="outline" disabled={busy !== null} onClick={() => setDeclining(invitation)}>
                  {t('myWorkspaces.invitation.decline', 'Decline')}
                </Button>
                <Button
                  variant="outline"
                  loading={busy === invitation.id}
                  disabled={busy !== null}
                  onClick={() => void answer(invitation, true)}
                >
                  {t('myWorkspaces.invitation.accept', 'Accept')}
                </Button>
              </div>
            </li>
          ))}
        </ul>
      </CardContent>

      <ConfirmAction
        open={declining !== null}
        onOpenChange={(open) => !open && setDeclining(null)}
        title={t('myWorkspaces.invitation.declineTitle', 'Decline the invitation to {workspace}?', {
          workspace: declining ? named(declining) : '',
        })}
        description={t(
          'myWorkspaces.invitation.declineText',
          'The link in the email stops working too. They see that you declined, and can invite you again.',
        )}
        confirmLabel={t('myWorkspaces.invitation.declineConfirm', 'Decline invitation')}
        cancelLabel={t('myWorkspaces.cancel', 'Cancel')}
        onConfirm={async () => {
          const invitation = declining;
          setDeclining(null);
          if (invitation !== null) await answer(invitation, false);
        }}
      />
    </Card>
  );
}
