'use client';

/** The shop's hours, and each branch's where it has its own. */

import { useState } from 'react';
import { FieldSelect } from '@/components/field-select';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { fetchAllPagesTyped } from '@/lib/api/fetch-all-pages';
import { api } from '@/lib/api/client';
import type { MenuBasics } from '@/lib/catalogue/use-menu-basics';
import { useTranslation } from '@whity/features/i18n';
import { Field } from './bits';
import { HoursEditor } from './hours-editor';

const SHOP = 'shop';

export function HoursTab({ basics, canWrite }: { basics: MenuBasics; canWrite: boolean }) {
  const t = useTranslation('admin');
  const { has } = useCapabilities();
  const seesUnits = has('ous:read');
  const [who, setWho] = useState(SHOP);
  const units = useFetch(async () => (seesUnits ? (await fetchAllPagesTyped<{ id: number; name: string }>((query) => api.GET('/api/v1/ous', { params: { query } }))).items : []), [seesUnits]);
  const id = who === SHOP ? 0 : Number(who);

  return (
    <div className="space-y-4">
      {(units.data?.length ?? 0) > 0 && (
        <div className="w-full sm:w-72">
          <Field id="hours-who" label={t('catalogue.hours.whose', 'Whose hours')}>
            <FieldSelect id="hours-who" value={who} onChange={setWho} options={[{ value: SHOP, label: t('catalogue.hours.shop', 'The whole shop') }, ...(units.data ?? []).map((u) => ({ value: String(u.id), label: u.name }))]} />
          </Field>
        </div>
      )}
      <HoursEditor type={who === SHOP ? 'workspace' : 'ou'} id={id} weekStart={basics.settings.week_start} canWrite={canWrite} />
    </div>
  );
}
