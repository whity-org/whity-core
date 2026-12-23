'use client';

/** /private-chats/reports — reported messages, for the people who handle them (WHIT-1745). `?r=` opens one. */

import { Suspense } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import { PrivateReports } from '@/components/private-chats/private-reports';

function Screen() {
  const router = useRouter();
  const selected = Number(useSearchParams().get('r') ?? '') || null;
  return <PrivateReports selected={selected} onSelect={(id) => router.push(id === null ? '/private-chats/reports' : `/private-chats/reports?r=${id}`, { scroll: false })} />;
}

export default function PrivateReportsPage() {
  return (
    <Suspense fallback={null}>
      <Screen />
    </Suspense>
  );
}
