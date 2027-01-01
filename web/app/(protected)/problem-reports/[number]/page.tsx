'use client';

import { useParams } from 'next/navigation';
import { OwnReport } from '@/components/problem-reports/own-report';

/** A person's own problem report: the thread, and writing back (WHIT-2180). The server's notices lead here. */
export default function OwnProblemReportPage() {
  const number = useParams<{ number: string }>()?.number ?? '';
  return <OwnReport key={number} number={Number(number)} />;
}
