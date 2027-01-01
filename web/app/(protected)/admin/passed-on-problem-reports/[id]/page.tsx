'use client';

import { useParams } from 'next/navigation';
import { PassedOnRecord } from '@/components/problem-reports/passed-on';

/** One report that was passed on, read only (WHIT-2180). The server's notices lead here. */
export default function PassedOnProblemReportPage() {
  const id = useParams<{ id: string }>()?.id ?? '';
  return <PassedOnRecord key={id} id={Number(id)} />;
}
