'use client';

import Link from 'next/link';
import { useEffect, useRef, useState } from 'react';
import { apiFetch } from '@/lib/api/client';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { CopyBlock } from '@whity/ui/copy-block';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@whity/ui/sheet';
import { Skeleton } from '@whity/ui/skeleton';
import { useTranslation } from '@whity/features/i18n';
import { usePhoneWidth } from '../data-feed/feed-shared';

interface Code {
  code: string;
  expires_at: string;
  address: string;
}

/**
 * Connect a computer (WHIT-2155): the line to run on it, and a code to type
 * there. The code works once, for ten minutes. The computer then appears on the
 * page behind this sheet and waits for an admin to compare its number.
 *
 * Mount it to open it, so each opening makes its own code.
 */
export function AddComputerSheet({ onClose }: { onClose: () => void }) {
  const t = useTranslation('admin');
  const phone = usePhoneWidth();
  const [code, setCode] = useState<Code | null>(null);
  // Core's reason, or '' when there is none and trying again may help.
  const [failed, setFailed] = useState<string | null>(null);
  const [over, setOver] = useState(false);
  const asked = useRef(false);

  const make = async () => {
    setFailed(null);
    setOver(false);
    setCode(null);
    try {
      const response = await apiFetch('/api/v1/printing/codes', { method: 'POST' });
      const answer = (await response.json()) as { data?: Code; details?: { code?: string } };
      if (response.ok && answer.data) setCode(answer.data);
      else setFailed(answer.details?.code ?? '');
    } catch {
      setFailed('');
    }
  };

  useEffect(() => {
    // Once per opening: a second code would end the first.
    if (asked.current) return;
    asked.current = true;
    void make();
  }, []);

  useEffect(() => {
    if (code === null) return;
    const timer = setTimeout(() => setOver(true), Math.max(0, Date.parse(code.expires_at) - Date.now()));
    return () => clearTimeout(timer);
  }, [code]);

  return (
    <Sheet open onOpenChange={(open) => !open && onClose()}>
      <SheetContent
        side={phone ? 'bottom' : 'right'}
        closeLabel={t('connections.new.close', 'Close')}
        className={phone ? 'max-h-[90dvh] overflow-y-auto rounded-t-2xl pb-[calc(1.25rem+env(safe-area-inset-bottom))]' : 'w-full overflow-y-auto sm:max-w-xl'}
        data-testid="add-computer-sheet"
      >
        <SheetHeader>
          <SheetTitle>{t('printers.add.title', 'Add a computer')}</SheetTitle>
          <SheetDescription>
            {t('printers.add.description', 'Do this on the computer the printer is connected to. You need to be an administrator of that computer.')}
          </SheetDescription>
        </SheetHeader>

        <div className="space-y-6 px-4 pb-4">
          {failed === 'no_handle' ? (
            <div className="grid justify-items-start gap-3">
              <Alert>
                <AlertDescription>{t('printers.add.noAddress', 'This workspace has no address yet, and the computer needs one to find it. An owner chooses it with the workspace’s name.')}</AlertDescription>
              </Alert>
              <Button variant="outline" asChild>
                <Link href="/workspaces">{t('printers.add.chooseAddress', 'Go to my workspaces')}</Link>
              </Button>
            </div>
          ) : failed === 'too_many_computers' ? (
            <Alert>
              <AlertDescription>{t('printers.add.full', 'This workspace has as many computers as it can. Remove one first.')}</AlertDescription>
            </Alert>
          ) : failed !== null ? (
            <div className="grid justify-items-start gap-3">
              <Alert variant="destructive">
                <AlertDescription>{t('printers.add.failed', 'A code could not be made. Try again.')}</AlertDescription>
              </Alert>
              <Button variant="outline" onClick={() => void make()}>{t('printers.tryAgain', 'Try again')}</Button>
            </div>
          ) : code === null ? (
            <Skeleton className="h-48 w-full" />
          ) : (
            <ol className="space-y-6">
              <li className="space-y-1">
                <p className="font-medium">{t('printers.add.step1', '1. Install Whity Runner on the computer')}</p>
                <p className="text-sm text-muted-foreground">{t('printers.add.step1Hint', 'It is a small program that works in the background, even when nobody is signed in.')}</p>
              </li>
              <li className="space-y-2">
                <p className="font-medium">{t('printers.add.step2', '2. Run this line on the computer')}</p>
                <CopyBlock
                  value={`whity-runner pair ${code.address}`}
                  copyLabel={t('connections.copy', 'Copy')}
                  copiedLabel={t('connections.copied', 'Copied')}
                  data-testid="pair-command"
                />
              </li>
              <li className="space-y-2">
                <p className="font-medium">{t('printers.add.step3', '3. Type this code when it asks')}</p>
                {over ? (
                  <div className="grid justify-items-start gap-3">
                    <p role="status" className="text-sm">{t('printers.add.over', 'This code has run out.')}</p>
                    <Button variant="outline" onClick={() => void make()}>{t('printers.add.another', 'Make a new code')}</Button>
                  </div>
                ) : (
                  <>
                    <p dir="ltr" className="rounded-lg border border-border bg-muted px-4 py-3 text-center font-mono text-2xl font-semibold tracking-widest" data-testid="pair-code">
                      {code.code}
                    </p>
                    <p className="text-sm text-muted-foreground">{t('printers.add.codeHint', 'It works once, for 10 minutes. Don’t send it to anyone.')}</p>
                  </>
                )}
              </li>
              <li className="space-y-1">
                <p className="font-medium">{t('printers.add.step4', '4. Come back here')}</p>
                <p className="text-sm text-muted-foreground">{t('printers.add.step4Hint', 'The computer appears on this page with a number. Check that the computer shows the same number, then let it print.')}</p>
              </li>
            </ol>
          )}
          <SheetFooter className="px-0">
            <Button variant="outline" onClick={onClose}>{t('connections.new.close', 'Close')}</Button>
          </SheetFooter>
        </div>
      </SheetContent>
    </Sheet>
  );
}
