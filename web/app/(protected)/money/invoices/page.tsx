'use client';

/** /money/invoices (WHIT-1318, design section 32 §5.2): see `InvoiceList`. */

import { InvoiceList } from '@/components/money/invoice-list';

export default function InvoicesPage() {
  return <InvoiceList side="sale" />;
}
