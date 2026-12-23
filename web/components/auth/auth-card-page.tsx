'use client';

import type { ReactNode } from 'react';
import Image from 'next/image';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { SkinSignIn } from '@/components/skin/skin-sign-in';
import { useBranding } from '@/lib/branding-context';

/**
 * The page around the forms beside sign-in: signing up, a forgotten password,
 * confirming an address, an invitation and recovery. One card under the
 * workspace's logo, or the skin's sign-in page when a skin is in use
 * (WHIT-1739), so a person who follows a link never leaves the brand.
 */
export function AuthCardPage({
  title,
  description,
  contentClassName,
  children,
}: {
  title: ReactNode;
  description?: ReactNode;
  contentClassName?: string;
  children: ReactNode;
}) {
  const branding = useBranding();

  if (branding.skin) {
    return (
      <SkinSignIn title={title} subtitle={description} skin={branding.skin}>
        <div className={contentClassName}>{children}</div>
      </SkinSignIn>
    );
  }

  return (
    <div className="min-h-screen flex items-center justify-center bg-gradient-to-br from-background to-muted p-4">
      <Card className="w-full max-w-md">
        <CardHeader className="text-center">
          {branding.logoWideUrl ? (
            <Image
              src={branding.logoWideUrl}
              alt={branding.siteName}
              width={220}
              height={40}
              className="h-10 w-auto max-w-[220px] object-contain mx-auto mb-2"
            />
          ) : null}
          <CardTitle className="text-2xl">{title}</CardTitle>
          {description && <CardDescription>{description}</CardDescription>}
        </CardHeader>
        <CardContent className={contentClassName}>{children}</CardContent>
      </Card>
    </div>
  );
}
