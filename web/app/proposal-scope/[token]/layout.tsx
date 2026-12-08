import type { Metadata } from 'next';

/** A proposal's scope (WHIT-1482): one customer's, so never indexed or followed. */
export const metadata: Metadata = {
  title: 'Proposal scope',
  robots: { index: false, follow: false },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return children;
}
