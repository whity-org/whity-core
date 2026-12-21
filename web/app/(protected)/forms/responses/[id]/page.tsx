'use client';

import { use } from 'react';
import { ResponsePage } from '@whity/features/forms';
import { useFormsEnv } from '@/lib/forms-env';

/** One form response, where the small QR code on its printout leads (WHIT-1708). */
export default function FormResponsePage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params);
  return <ResponsePage env={useFormsEnv()} submissionId={Number(id)} home="/dashboard" />;
}
