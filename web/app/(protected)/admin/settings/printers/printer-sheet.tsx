'use client';

import { useState } from 'react';
import { apiFetch } from '@/lib/api/client';
import { Input } from '@/components/ui/input';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@whity/ui/sheet';
import { Switch } from '@whity/ui/switch';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { usePhoneWidth } from '../data-feed/feed-shared';
import { LabelFields, labelFrom, labelWrong, typedLabel } from './label-fields';
import { KINDS, USUAL_LABEL, kindText, type ManagedPrinter, type PrinterKind, type PrintPlugin, type PrintRole } from './printers-shared';

/**
 * One printer (WHIT-2155): its name, what it prints, who may use it, and
 * whether it is on. It can't be on without a name and a role. Mount it to open
 * it, so it always starts from the printer as it is.
 */
export function PrinterSheet({ printer, roles, plugins, onClose, onSaved }: { printer: ManagedPrinter; roles: PrintRole[]; plugins: PrintPlugin[]; onClose: () => void; onSaved: () => void }) {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const phone = usePhoneWidth();
  const [name, setName] = useState(printer.name ?? printer.system_name.slice(0, 80));
  const [kind, setKind] = useState<PrinterKind>(printer.kind);
  const [chosen, setChosen] = useState<number[]>(printer.role_ids);
  const [allowed, setAllowed] = useState<string[]>(printer.plugins ?? []);
  // Opening a printer that was never set up means setting it up.
  const [on, setOn] = useState(printer.name === null ? true : printer.on);
  const [copies, setCopies] = useState(String(printer.max_copies));
  const [label, setLabel] = useState(() => typedLabel(printer.label ?? USUAL_LABEL));
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const most = Number(copies);
  const copiesWrong = kind !== 'document' && (!/^\d{1,4}$/.test(copies) || most < 1 || most > 1000);
  const kindChanged = kind !== printer.kind;

  const save = async () => {
    setSaving(true);
    setError(null);
    const failed = t('printers.edit.failed', 'The printer wasn’t saved. Try again.');
    try {
      const response = await apiFetch(`/api/v1/printing/printers/${printer.id}`, {
        method: 'PATCH',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          name: name.trim(),
          kind,
          on,
          role_ids: chosen,
          ...(plugins.length > 0 ? { plugins: allowed } : {}),
          ...(kind === 'label' ? { label: labelFrom(label) } : {}),
          // The usual number for another kind of printer, unless it was typed for it.
          ...(kind === 'document' || (kindChanged && copies === String(printer.max_copies)) ? { max_copies: null } : { max_copies: most }),
        }),
      });
      if (!response.ok) {
        setError(failed);
        return;
      }
      onSaved();
      onClose();
    } catch {
      setError(failed);
    } finally {
      setSaving(false);
    }
  };

  return (
    <Sheet open onOpenChange={(open) => !open && onClose()}>
      <SheetContent
        side={phone ? 'bottom' : 'right'}
        closeLabel={t('connections.new.close', 'Close')}
        className={phone ? 'max-h-[90dvh] overflow-y-auto rounded-t-2xl pb-[calc(1.25rem+env(safe-area-inset-bottom))]' : 'w-full overflow-y-auto sm:max-w-xl'}
        data-testid="printer-sheet"
      >
        <SheetHeader>
          <SheetTitle>{printer.name ?? t('printers.edit.new', 'Set up a printer')}</SheetTitle>
          <SheetDescription>
            {t('printers.edit.description', 'On the computer it is called {name}.', { name: printer.system_name })}
          </SheetDescription>
        </SheetHeader>
        <form
          className="space-y-6 px-4 pb-4"
          onSubmit={(e) => {
            e.preventDefault();
            void save();
          }}
        >
          <label className="block space-y-1.5">
            <span className="text-sm font-medium">{t('connections.new.name', 'Name')}</span>
            <Input value={name} maxLength={80} placeholder={t('printers.edit.namePlaceholder', 'Counter printer')} onChange={(e) => setName(e.target.value)} data-testid="printer-name" />
            <span className="block text-sm text-muted-foreground">{t('printers.edit.nameHint', 'What people see when they print.')}</span>
          </label>

          <fieldset>
            <legend className="mb-1 text-sm font-medium">{t('printers.edit.kind', 'What it prints')}</legend>
            {KINDS.map((option) => (
              <label key={option} className="flex min-h-10 items-center gap-2.5 text-sm max-sm:min-h-12">
                <input type="radio" name="printer-kind" checked={kind === option} onChange={() => setKind(option)} data-testid={`printer-kind-${option}`} />
                {kindText(option, t)}
              </label>
            ))}
          </fieldset>

          <fieldset>
            <legend className="text-sm font-medium">{t('printers.edit.roles', 'Who may use it')}</legend>
            <p className="mb-1 text-sm text-muted-foreground">{t('printers.edit.rolesHint', 'Choose at least one role.')}</p>
            {roles.map((role) => (
              <label key={role.id} className="flex min-h-10 items-center gap-2.5 text-sm max-sm:min-h-12">
                <Checkbox checked={chosen.includes(role.id)} onCheckedChange={(v) => setChosen((now) => (v === true ? [...now, role.id] : now.filter((id) => id !== role.id)))} />
                <span>
                  {role.name}
                  {!role.can_print && chosen.includes(role.id) && (
                    <span className="block text-sm text-muted-foreground">
                      {t('printers.edit.roleCantPrint', 'This role can’t print yet. Allow it under Roles: “Print on the workspace’s printers”.')}
                    </span>
                  )}
                </span>
              </label>
            ))}
          </fieldset>

          {kind !== 'document' && plugins.length > 0 && (
            <fieldset data-testid="printer-plugins">
              <legend className="text-sm font-medium">{t('printers.edit.plugins', 'Plugins that may use it')}</legend>
              <p className="mb-1 text-sm text-muted-foreground">
                {t('printers.edit.pluginsHint', 'A plugin prints for people who may use this printer themselves. In its own work it needs its own role above.')}
              </p>
              {plugins.map((plugin) => (
                <label key={plugin.key} className="flex min-h-10 items-center gap-2.5 text-sm max-sm:min-h-12">
                  <Checkbox checked={allowed.includes(plugin.key)} onCheckedChange={(v) => setAllowed((now) => (v === true ? [...now, plugin.key] : now.filter((key) => key !== plugin.key)))} />
                  <span>{language === 'ar' ? plugin.name.ar : plugin.name.en}</span>
                </label>
              ))}
            </fieldset>
          )}

          {kind === 'label' && <LabelFields value={label} saved={printer.kind === 'label' && printer.name !== null ? (printer.label ?? null) : null} onChange={setLabel} />}

          {kind !== 'document' && (
            <label className="block space-y-1.5">
              <span className="block text-sm font-medium">{t('printers.edit.copies', 'Most copies in one go')}</span>
              <Input value={copies} dir="ltr" inputMode="numeric" className="w-28" aria-invalid={copiesWrong} onChange={(e) => setCopies(e.target.value)} data-testid="printer-copies" />
              <span className="block text-sm text-muted-foreground">{t('printers.edit.copiesHint', 'From 1 to 1,000.')}</span>
            </label>
          )}

          <label className="flex min-h-10 items-center gap-3">
            <Switch checked={on} onCheckedChange={setOn} data-testid="printer-on" />
            <span className="text-sm">
              {t('printers.edit.on', 'People can print on it')}
              {!on && printer.on && <span className="block text-sm text-muted-foreground">{t('printers.edit.offHint', 'What waits for this printer is cancelled.')}</span>}
            </span>
          </label>

          {error !== null && (
            <Alert variant="destructive">
              <AlertDescription>{error}</AlertDescription>
            </Alert>
          )}

          <SheetFooter className="px-0">
            <Button type="button" variant="outline" onClick={onClose}>{t('connections.cancel', 'Cancel')}</Button>
            <Button type="submit" loading={saving} disabled={name.trim() === '' || copiesWrong || (kind === 'label' && labelWrong(label)) || (on && chosen.length === 0)} data-testid="printer-save">
              {t('connections.save', 'Save')}
            </Button>
          </SheetFooter>
        </form>
      </SheetContent>
    </Sheet>
  );
}
