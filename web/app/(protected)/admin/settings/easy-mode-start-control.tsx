'use client';

import { Checkbox } from '@whity/ui/checkbox';
import { useTranslation } from '@whity/features/i18n';
import { FieldSelect } from '@/components/field-select';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { humanizeCode } from '@/lib/plain-words';

/** The stored form for some roles: this, then the role ids with commas. */
const ROLES = 'roles:';
/** "For some roles" with none chosen yet, which can't be saved. */
export const EASY_FOR_NO_ROLE = ROLES;

/**
 * What a workspace's people start with (WHIT-1812): Full, Easy, or Easy for the
 * roles ticked below it.
 */
export function EasyModeStartControl({
  id,
  value,
  disabled,
  invalid,
  describedBy,
  someRoles,
  onChange,
}: {
  id: string;
  value: string;
  disabled?: boolean;
  invalid?: boolean;
  describedBy?: string;
  /** Offer "Easy for some roles". */
  someRoles: boolean;
  onChange: (value: string) => void;
}) {
  const t = useTranslation('admin');
  const forRoles = value.startsWith(ROLES);
  return (
    <div className="space-y-3">
      <FieldSelect
        id={id}
        value={forRoles ? ROLES : value}
        disabled={disabled}
        invalid={invalid}
        describedBy={describedBy}
        onChange={onChange}
        options={[
          { value: 'full', label: t('settings.easyMode.start.full', 'Full') },
          { value: 'easy', label: t('settings.easyMode.start.easy', 'Easy') },
          ...(someRoles ? [{ value: ROLES, label: t('settings.easyMode.start.roles', 'Easy for some roles') }] : []),
        ]}
      />
      {forRoles && someRoles && <Roles value={value} disabled={disabled} onChange={onChange} />}
    </div>
  );
}

function Roles({ value, disabled, onChange }: { value: string; disabled?: boolean; onChange: (value: string) => void }) {
  const t = useTranslation('admin');
  const chosen = value.slice(ROLES.length).split(',').filter(Boolean);
  const { data: roles, error } = useFetch(async () => {
    const { data, response } = await api.GET('/api/v1/roles', { params: { query: { per_page: 100 } } });
    if (!response.ok || data === undefined) throw new Error('roles');
    return data.data;
  }, []);

  if (error) {
    return (
      <p role="alert" className="text-xs font-medium text-destructive">
        {t('settings.easyMode.rolesFailed', 'The roles did not load. Reload the page to choose them.')}
      </p>
    );
  }
  return (
    <fieldset className="grid gap-1 rounded-lg border border-border p-3 sm:grid-cols-2">
      <legend className="px-1 text-xs text-muted-foreground">{t('settings.easyMode.rolesLabel', 'These roles start with easy mode')}</legend>
      {(roles ?? []).map((role) => (
        <label key={role.id} className="flex min-h-10 items-center gap-3 text-sm">
          <Checkbox
            checked={chosen.includes(String(role.id))}
            disabled={disabled}
            onCheckedChange={(checked) =>
              onChange(ROLES + (checked === true ? [...chosen, String(role.id)] : chosen.filter((one) => one !== String(role.id))).join(','))
            }
          />
          {humanizeCode(role.name)}
        </label>
      ))}
    </fieldset>
  );
}
