'use client';

import { useParams } from 'next/navigation';
import { TeamReport } from '@/components/problem-reports/team-report';

/** One problem report, for whoever looks after them (WHIT-2180). The server's notices lead here. */
export default function ProblemReportPage() {
  const number = useParams<{ number: string }>()?.number ?? '';
  return <TeamReport key={number} number={Number(number)} />;
}
