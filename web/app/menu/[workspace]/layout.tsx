import type { Metadata } from 'next';
import { menuShare } from '@/lib/share-cards/data';

/** The page's title and link preview, as the booking page has them (design 3.4 `SiteShareCards`). */
export async function generateMetadata({ params }: { params: Promise<{ workspace: string }> }): Promise<Metadata> {
  const share = await menuShare((await params).workspace);
  return {
    title: share.title,
    description: share.description,
    openGraph: { title: share.title, description: share.description, type: 'website' },
    twitter: { card: 'summary_large_image', title: share.title, description: share.description },
  };
}

export default function Layout({ children }: { children: React.ReactNode }) {
  return children;
}
