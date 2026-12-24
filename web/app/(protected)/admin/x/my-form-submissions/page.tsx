'use client';

import { useSearchParams } from 'next/navigation';
import { MySubmissionsScreen } from '@whity/features/forms';
import { MyApplication } from '@/components/guided-review/my-application';
import { useFormsEnv } from '@/lib/forms-env';

/** What a person has sent: `/admin/x/my-form-submissions`, and one of them with `id`. */
export default function MyFormSubmissionsPage() {
  const env = useFormsEnv();
  const search = useSearchParams();
  const id = /^\d+$/.test(search.get('id') ?? '') ? Number(search.get('id')) : null;
  const list = <MySubmissionsScreen key={id ?? 'all'} env={env} open={id} />;
  return id === null || search.get('whole') === '1' ? list : <MyApplication key={id} id={id} otherwise={list} />;
}
