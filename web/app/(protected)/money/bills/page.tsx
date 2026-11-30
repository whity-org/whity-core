'use client';

/** /money/bills (WHIT-1318, design section 32 §5.3): see `InvoiceList`. */

import { InvoiceList } from '@/components/money/invoice-list';

export default function BillsPage() {
  return <InvoiceList side="purchase" />;
}
