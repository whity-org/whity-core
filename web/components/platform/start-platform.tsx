'use client';

/**
 * Starting a platform (design section 45 §4.1, MK.2): a workspace without one
 * is told what it is, and whoever may set the rules starts it. It begins as a
 * draft that nobody can join, so a name is all it needs.
 */

import { useState } from 'react';
import { AdminHeader } from '@/components/admin/admin-header';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useCapabilities } from '@/hooks/useCapabilities';
import { PLATFORM_RULES, platformApi } from '@/lib/platform/api';
import { useTranslation } from '@whity/features/i18n';
import { Button } from '@whity/ui/button';
import { EmptyState } from '@whity/ui/empty-state';
import { Icon } from '@whity/ui/icon';
import { Problem, usePlatformErrorText } from './bits';
import { NamesFields, namesBody } from './fields';

export function StartPlatform({ onStarted }: { onStarted: () => void }) {
  const t = useTranslation('admin');
  const { has } = useCapabilities();
  const [open, setOpen] = useState(false);

  return (
    <div className="space-y-6">
      <AdminHeader title={t('marketplace.title', 'Platform')} description={t('marketplace.start.description', 'Let other workspaces sell under your name, on your terms.')} />
      <EmptyState
        icon={<Icon name="store" size={24} />}
        title={t('marketplace.start.title', 'You don’t run a platform yet')}
        description={t(
          'marketplace.start.body',
          'A platform is a place where many businesses sell. Each one keeps its own workspace, stock and customers. You decide who joins, the plans and the commission.'
        )}
        action={
          has(PLATFORM_RULES) ? (
            <Button onClick={() => setOpen(true)} data-testid="platform-start">
              {t('marketplace.start.action', 'Start a platform')}
            </Button>
          ) : undefined
        }
      />
      {open && <StartDialog onClose={() => setOpen(false)} onStarted={onStarted} />}
    </div>
  );
}

function StartDialog({ onClose, onStarted }: { onClose: () => void; onStarted: () => void }) {
  const t = useTranslation('admin');
  const errorText = usePlatformErrorText();
  const [names, setNames] = useState({ en: '', ar: '' });
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const start = async () => {
    const name = namesBody(names);
    if (name === null) {
      setProblem(t('marketplace.needName', 'Write a name in English or Arabic.'));
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      await platformApi.start({ name });
      onStarted();
    } catch (e) {
      setProblem(errorText(e));
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent data-testid="platform-start-dialog">
        <DialogHeader>
          <DialogTitle>{t('marketplace.start.action', 'Start a platform')}</DialogTitle>
          <DialogDescription>{t('marketplace.start.hint', 'Vendors and customers see this name. Nobody can join until you open it.')}</DialogDescription>
        </DialogHeader>
        <NamesFields id="platform-name" value={names} onChange={setNames} />
        <Problem>{problem}</Problem>
        <DialogFooter>
          <Button variant="outline" onClick={onClose} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void start()} loading={busy} data-testid="platform-start-save">
            {t('marketplace.start.save', 'Start it')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
