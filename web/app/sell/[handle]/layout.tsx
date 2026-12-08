import type { Metadata } from 'next';
import { sellShare } from '@/lib/share-cards/data';

/**
 * The page's title and link preview. The page itself is a client component;
 * this layout only adds metadata, as beside the join page.
 */
export async function generateMetadata({ params }: { params: Promise<{ handle: string }> }): Promise<Metadata> {
  const { title, description } = await sellShare((await params).handle);
  return { title, description, openGraph: { title, description, type: 'website' }, twitter: { card: 'summary', title, description } };
}

export default function Layout({ children }: { children: React.ReactNode }) {
  return children;
}
