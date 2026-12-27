import type { Metadata } from 'next';

/**
 * The sign-up page opens under many addresses (`?plan=`, `?plugin=`, a referral
 * code). This names the one a search engine should keep. The page itself is a
 * client component; this layout only adds metadata.
 */
export const metadata: Metadata = {
  alternates: { canonical: '/register' },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return children;
}
