'use client';

import { useState } from 'react';
import { apiFetch } from '@/lib/api/client';
import { Input } from '@/components/ui/input';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { CopyBlock } from '@whity/ui/copy-block';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@whity/ui/sheet';
import { ToggleGroup } from '@whity/ui/toggle-group';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { usePhoneWidth } from '../data-feed/feed-shared';
import { areaTitle, levelText, refusalText, type ConnectionsOverview, type Expiry, type Level, type MadeApiKey, type Scopes } from './connections-shared';

/** The choice in the service account list that makes a new one. */
const NEW_ACCOUNT = 'new';

/**
 * New key (WHIT-1497, design section 46 §3): a name, who the key works as, what
 * it may read and change, and when it expires; then the key itself, once.
 *
 * What can be chosen is what that person, or the service account's role, can do
 * now. The server checks it again, on every call. A side sheet on a computer, a
 * bottom sheet on a phone.
 */
export function NewApiKeySheet({
  open,
  overview,
  onOpenChange,
  onMade,
}: {
  open: boolean;
  overview: ConnectionsOverview;
  onOpenChange: (open: boolean) => void;
  onMade: () => void;
}) {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const phone = usePhoneWidth();
  const [name, setName] = useState('');
  const [kind, setKind] = useState<'personal' | 'service'>('personal');
  const [accountId, setAccountId] = useState<string>(NEW_ACCOUNT);
  const [accountName, setAccountName] = useState('');
  const [roleId, setRoleId] = useState('');
  const [scopes, setScopes] = useState<Scopes>({});
  const [expiry, setExpiry] = useState<Expiry>('1y');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [made, setMade] = useState<MadeApiKey | null>(null);

  const newAccount = kind === 'service' && accountId === NEW_ACCOUNT;
  const account = overview.service_accounts.find((a) => String(a.id) === accountId);
  const role = overview.roles.find((r) => String(r.id) === (newAccount ? roleId : String(account?.role.id ?? '')));

  /** How far the key could go in an area, with the person or role chosen. */
  const reach = (area: string): Level | null =>
    kind === 'personal' ? (overview.areas.find((a) => a.key === area)?.mine ?? null) : (role?.areas[area] ?? null);

  // Only what is still within reach is sent: changing the role can take some away.
  const chosen: Scopes = {};
  for (const [area, level] of Object.entries(scopes)) {
    const can = reach(area);
    if (can !== null) chosen[area] = can === 'read' ? 'read' : level;
  }

  const reset = () => {
    setName('');
    setKind('personal');
    setAccountId(NEW_ACCOUNT);
    setAccountName('');
    setRoleId('');
    setScopes({});
    setExpiry('1y');
    setError(null);
    setMade(null);
  };

  const close = (next: boolean) => {
    if (!next) reset();
    onOpenChange(next);
  };

  const choose = (area: string, level: string) =>
    setScopes((now) => {
      const next = { ...now };
      if (level === 'read' || level === 'write') next[area] = level;
      else delete next[area];
      return next;
    });

  const create = async () => {
    setSaving(true);
    setError(null);
    const response = await apiFetch('/api/v1/connections/keys', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        name: name.trim(),
        kind,
        scopes: chosen,
        expiry,
        ...(kind === 'service' && {
          service_account: newAccount ? { name: accountName.trim(), role_id: Number(roleId) } : { id: Number(accountId) },
        }),
      }),
    });
    setSaving(false);
    if (!response.ok) {
      setError(await refusalText(response, t('connections.new.failed', 'The key could not be made. Try again.'), t));
      return;
    }
    setMade(((await response.json()) as { data: MadeApiKey }).data);
    onMade();
  };

  const expiryLabel = (value: Expiry): string =>
    value === '90d'
      ? t('connections.expiry.days90', '90 days')
      : value === '1y'
        ? t('connections.expiry.year', '1 year')
        : t('connections.expiry.never', 'Never');

  const ready =
    name.trim() !== '' && Object.keys(chosen).length > 0 && (!newAccount || (accountName.trim() !== '' && roleId !== ''));

  return (
    <Sheet open={open} onOpenChange={close}>
      <SheetContent
        side={phone ? 'bottom' : 'right'}
        closeLabel={t('connections.new.close', 'Close')}
        className={
          phone
            ? 'max-h-[90dvh] overflow-y-auto rounded-t-2xl pb-[calc(1.25rem+env(safe-area-inset-bottom))]'
            : 'w-full overflow-y-auto sm:max-w-xl'
        }
        data-testid="api-key-sheet"
      >
        <SheetHeader>
          <SheetTitle>{made === null ? t('connections.new.title', 'New key') : t('connections.made.title', 'Your key is ready')}</SheetTitle>
          <SheetDescription>
            {made === null
              ? t('connections.new.description', 'One key for each program, so you can stop one without stopping the others.')
              : t('connections.made.description', 'Put the key and the address in the program you are connecting.')}
          </SheetDescription>
        </SheetHeader>

        {made === null ? (
          <div className="space-y-6 px-4 pb-4">
            <label className="block space-y-1.5">
              <span className="text-sm font-medium">{t('connections.new.name', 'Name')}</span>
              <Input
                value={name}
                maxLength={120}
                placeholder={t('connections.new.namePlaceholder', 'Website forms')}
                onChange={(e) => setName(e.target.value)}
                data-testid="api-key-name"
              />
            </label>

            {overview.can_manage && (
              <fieldset className="space-y-3">
                <legend className="mb-2 text-sm font-medium">{t('connections.new.actsAs', 'The key works as')}</legend>
                <label className="flex items-start gap-2 text-sm">
                  <input type="radio" name="api-key-kind" className="mt-1" checked={kind === 'personal'} onChange={() => setKind('personal')} />
                  <span>
                    {t('connections.new.personal', 'Me')}
                    <span className="block text-sm text-muted-foreground">
                      {t('connections.new.personalHint', 'It has your permissions, and stops if you leave the workspace.')}
                    </span>
                  </span>
                </label>
                <label className="flex items-start gap-2 text-sm">
                  <input
                    type="radio"
                    name="api-key-kind"
                    className="mt-1"
                    checked={kind === 'service'}
                    onChange={() => setKind('service')}
                    data-testid="api-key-kind-service"
                  />
                  <span>
                    {t('connections.new.service', 'A service account')}
                    <span className="block text-sm text-muted-foreground">
                      {t('connections.new.serviceHint', 'It has a role of its own, keeps working when people leave, and does not use a seat.')}
                    </span>
                  </span>
                </label>

                {kind === 'service' && (
                  <div className="space-y-4 ps-6">
                    {overview.service_accounts.length > 0 && (
                      <div className="space-y-1.5">
                        <span className="text-sm font-medium">{t('connections.new.account', 'Which service account')}</span>
                        <Select value={accountId} onValueChange={setAccountId}>
                          <SelectTrigger className="w-full" aria-label={t('connections.new.account', 'Which service account')} data-testid="api-key-account">
                            <SelectValue />
                          </SelectTrigger>
                          <SelectContent>
                            <SelectItem value={NEW_ACCOUNT}>{t('connections.new.accountNew', 'A new one')}</SelectItem>
                            {overview.service_accounts.map((a) => (
                              <SelectItem key={a.id} value={String(a.id)}>
                                {t('connections.new.accountWithRole', '{name} ({role})', { name: a.name, role: a.role.name })}
                              </SelectItem>
                            ))}
                          </SelectContent>
                        </Select>
                      </div>
                    )}
                    {newAccount && (
                      <>
                        <label className="block space-y-1.5">
                          <span className="text-sm font-medium">{t('connections.new.accountName', 'Name of the service account')}</span>
                          <Input
                            value={accountName}
                            maxLength={120}
                            placeholder={t('connections.new.accountNamePlaceholder', 'Website')}
                            onChange={(e) => setAccountName(e.target.value)}
                            data-testid="api-key-account-name"
                          />
                        </label>
                        <div className="space-y-1.5">
                          <span className="text-sm font-medium">{t('connections.new.role', 'Role')}</span>
                          <Select value={roleId} onValueChange={setRoleId}>
                            <SelectTrigger className="w-full" aria-label={t('connections.new.role', 'Role')} data-testid="api-key-role">
                              <SelectValue placeholder={t('connections.new.roleChoose', 'Choose a role')} />
                            </SelectTrigger>
                            <SelectContent>
                              {overview.roles.map((r) => (
                                <SelectItem key={r.id} value={String(r.id)}>{r.name}</SelectItem>
                              ))}
                            </SelectContent>
                          </Select>
                        </div>
                      </>
                    )}
                  </div>
                )}
              </fieldset>
            )}

            <fieldset>
              <legend className="text-sm font-medium">{t('connections.new.scopes', 'What it’s for')}</legend>
              {kind === 'service' && role === undefined ? (
                <p className="pt-1 text-sm text-muted-foreground">
                  {newAccount
                    ? t('connections.new.scopesAfterRole', 'Choose a role first. A key can do at most what its role can.')
                    : t('connections.new.roleTooWide', 'This service account has permissions you don’t have, so you can’t make keys for it.')}
                </p>
              ) : (
                <ul className="divide-y divide-border">
                  {overview.areas.map((area) => {
                    const can = reach(area.key);
                    const title = areaTitle(area, area.key, language);
                    return (
                      <li
                        key={area.key}
                        className="flex min-h-12 flex-wrap items-center justify-between gap-x-3 gap-y-1 py-2 text-sm"
                        data-testid={`api-key-scope-${area.key}`}
                      >
                        <span>{title}</span>
                        {can === null ? (
                          <span className="text-muted-foreground">
                            {kind === 'personal'
                              ? t('connections.new.notYours', 'You don’t have access')
                              : t('connections.new.notInRole', 'Not in this role')}
                          </span>
                        ) : (
                          <ToggleGroup
                            label={title}
                            required
                            className="max-sm:[&_button]:h-11"
                            value={chosen[area.key] ?? 'none'}
                            onChange={(value) => choose(area.key, String(value))}
                            options={[
                              { value: 'none', label: levelText(null, t) },
                              { value: 'read', label: levelText('read', t) },
                              ...(can === 'write' ? [{ value: 'write', label: levelText('write', t) }] : []),
                            ]}
                          />
                        )}
                      </li>
                    );
                  })}
                </ul>
              )}
            </fieldset>

            <fieldset className="space-y-2">
              <legend className="mb-2 text-sm font-medium">{t('connections.new.expiry', 'Expires after')}</legend>
              {overview.expiries.map((value) => (
                <label key={value} className="flex items-center gap-2 text-sm max-sm:min-h-11">
                  <input type="radio" name="api-key-expiry" checked={expiry === value} onChange={() => setExpiry(value)} />
                  {expiryLabel(value)}
                </label>
              ))}
            </fieldset>

            {error !== null && (
              <Alert variant="destructive">
                <AlertDescription>{error}</AlertDescription>
              </Alert>
            )}

            <SheetFooter className="px-0">
              <Button variant="outline" onClick={() => close(false)}>
                {t('connections.cancel', 'Cancel')}
              </Button>
              <Button onClick={create} disabled={saving || !ready} data-testid="api-key-create">
                {t('connections.new.create', 'Make key')}
              </Button>
            </SheetFooter>
          </div>
        ) : (
          <div className="space-y-5 px-4 pb-4">
            <CopyBlock
              caption={t('connections.made.key', 'Key')}
              value={made.secret}
              copyLabel={t('connections.copy', 'Copy')}
              copiedLabel={t('connections.copied', 'Copied')}
              data-testid="api-key-secret"
            />
            <Alert>
              <AlertDescription>{t('connections.made.once', 'Copy the key now and keep it somewhere safe. You won’t see it again.')}</AlertDescription>
            </Alert>
            <CopyBlock
              caption={t('connections.address', 'Address for programs')}
              value={made.address}
              copyLabel={t('connections.copy', 'Copy')}
              copiedLabel={t('connections.copied', 'Copied')}
            />
            <CopyBlock
              caption={t('connections.made.try', 'To check the key works, run this in a terminal')}
              value={`curl -H "Authorization: Bearer ${made.secret}" ${made.address}/connections/this-key`}
              copyLabel={t('connections.copy', 'Copy')}
              copiedLabel={t('connections.copied', 'Copied')}
            />
            <SheetFooter className="px-0">
              <Button onClick={() => close(false)} data-testid="api-key-done">
                {t('connections.made.done', 'Done')}
              </Button>
            </SheetFooter>
          </div>
        )}
      </SheetContent>
    </Sheet>
  );
}
