'use client';

/**
 * Adding or changing a place stock is kept (WHIT-1232, register IV.7): a
 * warehouse, shop or van, with a name in Arabic and English, a short code and
 * an address. One main button.
 */

import { useState } from 'react';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { BilingualInput, type BilingualValue } from '@/components/bilingual-input';
import { Button } from '@whity/ui/button';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useFetch } from '@/hooks/useFetch';
import { useTranslation } from '@whity/features/i18n';
import { useInventoryRefusal } from '@/components/inventory/use-inventory-refusal';
import { inventoryApi, type InventoryLocation } from '@/lib/inventory/api';

const WHOLE_COMPANY = 'none';

export function PlaceFormDialog({
  open,
  onOpenChange,
  place,
  onSaved,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  place: InventoryLocation | null;
  onSaved: (place: InventoryLocation) => void;
}) {
  const t = useTranslation('admin');
  const refused = useInventoryRefusal();
  const [names, setNames] = useState<BilingualValue>(() => ({ ...(place?.names ?? {}) }));
  const [code, setCode] = useState(place?.code ?? '');
  const [address, setAddress] = useState(place?.address ?? '');
  // The branch whose people work with this place's stock (WHIT-1897).
  const branches = useFetch(() => inventoryApi.branches(), []);
  const limited = branches.data?.limited === true;
  const choices = branches.data?.data ?? [];
  const [branch, setBranch] = useState<string>(place?.ou_id != null ? String(place.ou_id) : '');
  const [saving, setSaving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const save = async () => {
    const clean = Object.fromEntries(Object.entries(names).filter(([, v]) => typeof v === 'string' && v.trim() !== '')) as Record<string, string>;
    if (Object.keys(clean).length === 0) {
      setProblem(t('inventory.error.placeName', 'Give the place a name.'));
      return;
    }
    setSaving(true);
    setProblem(null);
    try {
      const ouId = branch === '' ? null : Number(branch);
      const body = {
        name: clean,
        code: code.trim(),
        address: address.trim(),
        ...(ouId === (place?.ou_id ?? null) ? {} : { ou_id: ouId }),
      };
      onSaved(place === null ? await inventoryApi.createLocation(body) : await inventoryApi.updateLocation(place.id, body));
    } catch (error) {
      setProblem(refused(error));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-lg" data-testid="place-form">
        <DialogHeader>
          <DialogTitle>{place === null ? t('inventory.place.new', 'New place') : t('inventory.place.change', 'Change place')}</DialogTitle>
          <DialogDescription>{t('inventory.place.hint', 'A warehouse, shop or van where you keep stock.')}</DialogDescription>
        </DialogHeader>
        <form
          className="space-y-4"
          onSubmit={(e) => {
            e.preventDefault();
            void save();
          }}
        >
          <BilingualInput id="place-name" label={t('inventory.field.name', 'Name')} value={names} onChange={setNames} required />
          <Input
            id="place-code"
            dir="ltr"
            className="font-mono"
            label={t('inventory.field.code', 'Short code')}
            value={code}
            onChange={(e) => setCode(e.target.value)}
          />
          <Input id="place-address" label={t('inventory.field.address', 'Address')} value={address} onChange={(e) => setAddress(e.target.value)} />
          {choices.length > (limited ? 1 : 0) && (
            <div className="space-y-1.5">
              <label className="text-sm font-medium" htmlFor="place-branch">
                {t('inventory.field.branch', 'Branch')}
              </label>
              <Select value={branch === '' && !limited ? WHOLE_COMPANY : branch} onValueChange={(v) => setBranch(v === WHOLE_COMPANY ? '' : v)}>
                <SelectTrigger id="place-branch" data-testid="place-branch">
                  <SelectValue placeholder={t('inventory.place.chooseBranch', 'Choose a branch')} />
                </SelectTrigger>
                <SelectContent>
                  {!limited && <SelectItem value={WHOLE_COMPANY}>{t('inventory.place.noBranch', 'No branch')}</SelectItem>}
                  {choices.map((b) => (
                    <SelectItem key={b.id} value={String(b.id)}>
                      <bdi>{b.name}</bdi>
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              {!limited && (
                <p className="text-sm text-muted-foreground">
                  {t('inventory.place.branchHint', 'People who work with one branch see the stock of its places only. A place with no branch is for people who see the whole company.')}
                </p>
              )}
            </div>
          )}
          {problem && (
            <Alert variant="destructive">
              <AlertDescription>{problem}</AlertDescription>
            </Alert>
          )}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={saving}>
              {t('action.cancel', 'Cancel')}
            </Button>
            <Button type="submit" loading={saving} data-testid="place-form-save">
              {place === null ? t('inventory.place.add', 'Add place') : t('inventory.place.save', 'Save')}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
