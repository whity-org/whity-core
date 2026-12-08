'use client';

/** /money/invoices/[id] (WHIT-1318, design section 32 §5.2): see `InvoiceRecord`. */

import { use } from 'react';
import { InvoiceRecord } from '@/components/money/invoice-record';

export default function InvoicePage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params);
  return <InvoiceRecord side="sale" id={Number(id)} />;
}
