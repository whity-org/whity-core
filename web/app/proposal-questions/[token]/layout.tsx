import type { Metadata } from 'next';

/** Questions for one customer (WHIT-1488), so never indexed or followed. */
export const metadata: Metadata = {
  title: 'Questions',
  robots: { index: false, follow: false },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return children;
}
