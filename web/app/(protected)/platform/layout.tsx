import { PlatformFrame } from '@/components/platform/platform-frame';

/** Operations › Platform (WHIT-1519, design section 45 §4.4, MK.2). */
export default function Layout({ children }: { children: React.ReactNode }) {
  return <PlatformFrame>{children}</PlatformFrame>;
}
