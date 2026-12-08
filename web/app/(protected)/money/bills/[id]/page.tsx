'use client';

/** /money/bills/[id] (WHIT-1318, design section 32 §5.3): see `InvoiceRecord`. */

import { use } from 'react';
import { InvoiceRecord } from '@/components/money/invoice-record';

export default function BillPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params);
  return <InvoiceRecord side="purchase" id={Number(id)} />;
}
