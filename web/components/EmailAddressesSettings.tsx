'use client';

import { useCallback, useEffect, useState } from 'react';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { Button } from '@whity/ui/button';
import { Badge } from '@whity/ui/badge';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@whity/features/i18n';
import { WHITY_ID_ADDRESSES_HREF } from '@/components/sso-login-buttons';
import { IconExternalLink, IconMail, IconPlus } from '@tabler/icons-react';

/**
 * Self-service multi-email management (WC-54fb5c37): list/add/verify/
 * resend/set-primary/remove atop the backend's profile_emails-based
 * /api/v1/me/emails surface (MeEmailsApiHandler). The existing single-email
 * PATCH /api/v1/me field (see profile-form.tsx) stays as a special case —
 * this is the full multi-address surface.
 *
 * Per the System-Tenant Context & Per-Caller UX Gating rule: never present an
 * action the backend will reject — Remove is disabled for the only address
 * and for the current primary (the backend enforces both regardless; this
 * just avoids a guaranteed-failing round trip).
 */
interface ProfileEmail {
  id: number;
  email: string;
  verified: boolean;
  isPrimary: boolean;
  createdAt: string;
  /** `whity_id` when the address is kept in the person's Whity ID (WHIT-1549). */
  managedBy?: string | null;
}

export function EmailAddressesSettings() {
  const { addToast } = useToast();
  const t = useTranslation('auth');
  const [emails, setEmails] = useState<ProfileEmail[]>([]);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState(false);
  const [busyId, setBusyId] = useState<number | null>(null);
  const [adding, setAdding] = useState(false);
  const [newEmail, setNewEmail] = useState('');
  // Asked for once the server says the account has a password.
  const [passwordNeeded, setPasswordNeeded] = useState(false);
  const [password, setPassword] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    setLoadError(false);
    try {
      const { data, response: res } = await api.GET('/api/v1/me/emails');
      if (!res.ok) {
        setLoadError(true);
        setEmails([]);
        return;
      }
      const body = (data ?? {}) as { data?: ProfileEmail[] };
      setEmails(Array.isArray(body.data) ? body.data : []);
    } catch {
      setLoadError(true);
      setEmails([]);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    // Deferred off the synchronous effect tick, matching SessionsSettings.
    void Promise.resolve().then(load);
  }, [load]);

  const handleAdd = async (event: React.FormEvent) => {
    event.preventDefault();
    const email = newEmail.trim();
    if (email === '') {
      return;
    }

    setAdding(true);
    try {
      const { error, response: res } = await api.POST('/api/v1/me/emails', {
        body: passwordNeeded ? { email, current_password: password } : { email },
      });
      if (!res.ok) {
        const body = (error ?? {}) as { error?: string; details?: { reason?: string } };
        if (body.details?.reason === 'password_needed') {
          setPasswordNeeded(true);
          return;
        }
        if (body.details?.reason === 'password_wrong') {
          setPassword('');
          addToast(t('emails.add.passwordWrong', 'That is not your current password.'), 'error');
          return;
        }
        addToast(
          body.error ||
            t('emails.add.errorWithStatus', 'Failed to add email address ({status}).', {
              status: res.status,
            }),
          'error'
        );
        return;
      }
      addToast(
        t('emails.add.success', 'Verification email sent — check your inbox.'),
        'success'
      );
      setNewEmail('');
      setPassword('');
      setPasswordNeeded(false);
      await load();
    } catch {
      addToast(t('emails.add.error', 'Failed to add email address.'), 'error');
    } finally {
      setAdding(false);
    }
  };

  const resendVerification = async (item: ProfileEmail) => {
    setBusyId(item.id);
    try {
      const { error, response: res } = await api.POST('/api/v1/me/emails/{id}/resend-verification', {
        params: { path: { id: item.id } },
      });
      if (!res.ok) {
        const body = (error ?? {}) as { error?: string };
        addToast(
          body.error || t('emails.resend.error', 'Failed to resend verification email.'),
          'error'
        );
        return;
      }
      addToast(t('emails.resend.success', 'Verification email sent.'), 'success');
    } catch {
      addToast(t('emails.resend.error', 'Failed to resend verification email.'), 'error');
    } finally {
      setBusyId(null);
    }
  };

  const setPrimary = async (item: ProfileEmail) => {
    setBusyId(item.id);
    try {
      const { error, response: res } = await api.POST('/api/v1/me/emails/{id}/set-primary', {
        params: { path: { id: item.id } },
      });
      if (!res.ok) {
        const body = (error ?? {}) as { error?: string };
        addToast(body.error || t('emails.setPrimary.error', 'Failed to set as primary.'), 'error');
        return;
      }
      addToast(t('emails.setPrimary.success', 'Primary email updated.'), 'success');
      await load();
    } catch {
      addToast(t('emails.setPrimary.error', 'Failed to set as primary.'), 'error');
    } finally {
      setBusyId(null);
    }
  };

  const remove = async (item: ProfileEmail) => {
    setBusyId(item.id);
    try {
      const { error, response: res } = await api.DELETE('/api/v1/me/emails/{id}', {
        params: { path: { id: item.id } },
      });
      if (!res.ok && res.status !== 404) {
        const body = (error ?? {}) as { error?: string };
        addToast(body.error || t('emails.remove.error', 'Failed to remove email address.'), 'error');
        return;
      }
      addToast(t('emails.remove.success', 'Email address removed.'), 'success');
      setEmails((prev) => prev.filter((e) => e.id !== item.id));
    } catch {
      addToast(t('emails.remove.error', 'Failed to remove email address.'), 'error');
    } finally {
      setBusyId(null);
    }
  };

  return (
    <div className="space-y-4">
      {loading ? (
        <div className="flex items-center justify-center py-6">
          <div className="animate-spin rounded-full h-6 w-6 border-b-2 border-primary"></div>
        </div>
      ) : loadError ? (
        <div className="text-sm text-destructive" data-testid="emails-load-error">
          {t('emails.load.error', 'Failed to load your email addresses.')}{' '}
          <button type="button" onClick={() => void load()} className="underline font-medium">
            {t('emails.load.retry', 'Retry')}
          </button>
        </div>
      ) : (
        <ul className="divide-y divide-border" data-testid="emails-list">
          {emails.map((item) => {
            const canRemove = !item.isPrimary && emails.length > 1;
            const busy = busyId === item.id;
            const inWhityId = item.managedBy === 'whity_id';
            return (
              <li
                key={item.id}
                className="flex flex-col gap-2 py-3 first:pt-0 sm:flex-row sm:items-center sm:justify-between"
                data-testid={`email-row-${item.id}`}
              >
                <div className="min-w-0 flex items-start gap-3">
                  <IconMail className="w-5 h-5 mt-0.5 shrink-0 text-muted-foreground" />
                  <div className="min-w-0">
                    <p className="text-sm font-medium text-foreground truncate">
                      {item.email}
                      {item.isPrimary && (
                        <Badge className="ms-2 align-middle" data-testid="email-primary-badge">
                          {t('emails.primaryBadge', 'Primary')}
                        </Badge>
                      )}
                      {!item.verified && (
                        <Badge
                          variant="outline"
                          className="ms-2 align-middle"
                          data-testid={`email-unverified-badge-${item.id}`}
                        >
                          {t('emails.unverifiedBadge', 'Unverified')}
                        </Badge>
                      )}
                    </p>
                    {inWhityId && (
                      <p className="text-sm text-muted-foreground" data-testid={`email-managed-${item.id}`}>
                        {t('emails.managed', 'Comes from your Whity ID. To remove it, remove it there.')}
                      </p>
                    )}
                  </div>
                </div>
                <div className="flex shrink-0 gap-2">
                  {!item.verified && (
                    <Button
                      type="button"
                      size="sm"
                      variant="outline"
                      disabled={busy}
                      onClick={() => void resendVerification(item)}
                      data-testid={`email-resend-${item.id}`}
                    >
                      {t('emails.resend', 'Resend verification')}
                    </Button>
                  )}
                  {item.verified && !item.isPrimary && (
                    <Button
                      type="button"
                      size="sm"
                      variant="outline"
                      disabled={busy}
                      onClick={() => void setPrimary(item)}
                      data-testid={`email-set-primary-${item.id}`}
                    >
                      {t('emails.setPrimary', 'Set as primary')}
                    </Button>
                  )}
                  {inWhityId ? (
                  <Button asChild size="sm" variant="outline" className="gap-2">
                    <a href={WHITY_ID_ADDRESSES_HREF} target="_blank" rel="noopener noreferrer" data-testid={`email-manage-${item.id}`}>
                      <IconExternalLink className="w-4 h-4" aria-hidden="true" />
                      {t('emails.manage', 'Manage in Whity ID')}
                    </a>
                  </Button>
                  ) : (
                  <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    disabled={busy || !canRemove}
                    onClick={() => void remove(item)}
                    className="text-destructive"
                    title={
                      !canRemove
                        ? item.isPrimary
                          ? t(
                              'emails.remove.blocked.primary',
                              'Set a different address as primary before removing this one'
                            )
                          : t(
                              'emails.remove.blocked.last',
                              'You must keep at least one email address'
                            )
                        : undefined
                    }
                    data-testid={`email-remove-${item.id}`}
                  >
                    {t('emails.remove', 'Remove')}
                  </Button>
                  )}
                </div>
              </li>
            );
          })}
        </ul>
      )}

      <form onSubmit={(e) => void handleAdd(e)} className="flex flex-wrap items-end gap-2 pt-2">
        <Input
          type="email"
          placeholder={t('emails.add.placeholder', 'Add another email address')}
          value={newEmail}
          onChange={(e) => setNewEmail(e.target.value)}
          disabled={adding}
          className="max-w-sm"
          data-testid="email-add-input"
        />
        {passwordNeeded && (
          <div className="w-full max-w-sm space-y-1">
            <label htmlFor="email-add-password" className="text-sm font-medium text-foreground">
              {t('emails.add.password', 'Enter your current password to add this address')}
            </label>
            <Input
              id="email-add-password"
              type="password"
              autoComplete="current-password"
              autoFocus
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              disabled={adding}
              data-testid="email-add-password"
            />
          </div>
        )}
        <Button type="submit" variant="outline" disabled={adding || newEmail.trim() === '' || (passwordNeeded && password === '')} className="gap-2" data-testid="email-add-submit">
          <IconPlus className="w-4 h-4" />
          {t('emails.add.submit', 'Add')}
        </Button>
      </form>
    </div>
  );
}
