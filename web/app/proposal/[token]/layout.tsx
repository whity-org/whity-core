import type { Metadata } from 'next';

/** The customer's proposal page (WHIT-1482): one customer's, so never indexed or followed. */
export const metadata: Metadata = {
  title: 'Proposal',
  robots: { index: false, follow: false },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return children;
}
