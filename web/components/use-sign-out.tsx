'use client';

import { useRef, useState, type ReactNode } from 'react';
import {
  AlertDialog,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@whity/ui/alert-dialog';
import { Button } from '@whity/ui/button';
import { useTranslation } from '@whity/features/i18n';
import { useAuth } from '@/lib/auth-context';

/**
 * Every Sign out button (WHIT-2343). It leaves only once the server has ended
 * the session. Otherwise the person stays where they are and `problem` says they
 * are still signed in, until they try again or close it: on a shared computer,
 * a sign-in page would have told them it was done.
 *
 * Render `problem` outside any menu that closes when its item is chosen.
 */
export function useSignOut(onSignedOut: () => void): { signOut: () => void; signingOut: boolean; problem: ReactNode } {
  const t = useTranslation('common');
  const { logout } = useAuth();
  const [signingOut, setSigningOut] = useState(false);
  const [failed, setFailed] = useState(false);
  const running = useRef(false);

  const signOut = () => {
    if (running.current) return;
    running.current = true;
    setSigningOut(true);
    void logout()
      .then(
        () => {
          setFailed(false);
          onSignedOut();
        },
        () => setFailed(true),
      )
      .finally(() => {
        running.current = false;
        setSigningOut(false);
      });
  };

  const problem = (
    <AlertDialog open={failed} onOpenChange={(open) => !open && !signingOut && setFailed(false)}>
      <AlertDialogContent data-testid="sign-out-failed">
        <AlertDialogHeader>
          <AlertDialogTitle>{t('signOut.failed.title', 'You are still signed in')}</AlertDialogTitle>
          <AlertDialogDescription>
            {t(
              'signOut.failed.body',
              'Signing out didn’t work. Check your connection and try again. If other people use this device, don’t leave it like this.',
            )}
          </AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogCancel disabled={signingOut}>{t('signOut.failed.stay', 'Stay signed in')}</AlertDialogCancel>
          <Button type="button" onClick={signOut} disabled={signingOut} data-testid="sign-out-again">
            {signingOut ? t('signOut.failed.trying', 'Signing out…') : t('signOut.failed.again', 'Try again')}
          </Button>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  );

  return { signOut, signingOut, problem };
}
