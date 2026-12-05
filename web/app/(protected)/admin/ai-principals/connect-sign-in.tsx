'use client';

import { useEffect, useState } from 'react';
import { CopyBlock } from '@whity/ui/copy-block';
import { Button } from '@whity/ui/button';
import { Alert, AlertDescription, AlertTitle } from '@whity/ui/alert';
import { IconCircleCheck, IconExternalLink } from '@tabler/icons-react';
import { useTranslation } from '@whity/features/i18n';
import type { McpClientSpec } from '@whity/features/mcp';
import { apiFetch } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import type { McpSignInWorkspace } from './types';

/** How often to ask whether the app has signed in yet. */
const POLL_MS = 3000;

/**
 * Setting up an app that connects by signing in (WHIT-1528): no key to paste.
 * One button copies the address and opens the app's own page for adding it;
 * the person signs in from there and picks the workspace.
 *
 * Gemini's own button names stay in English: its connected apps exist only in
 * English, so that is what the person sees there.
 */
export function ConnectSignIn({ client, url }: { client: McpClientSpec; url: string }) {
  const t = useTranslation('admin');
  const { addToast } = useToast();
  const signIn = client.signIn;
  if (signIn === undefined) return null;
  const app = client.name;
  const copyError = () =>
    addToast(t('aiPrincipals.connect.copyError', 'Could not copy. Select the text and copy it yourself.'), 'error');

  return (
    <div className="space-y-5">
      <div className="space-y-1 rounded-md border border-border bg-muted/40 p-3 text-sm">
        <p className="font-medium">{t('aiPrincipals.connect.gemini.needs', 'What Google asks for')}</p>
        <ul className="list-disc space-y-1 ps-5 text-muted-foreground">
          <li>{t('aiPrincipals.connect.gemini.needsAccount', 'A personal Google account, 18 or over, in the United States. Work and school accounts can’t do this yet.')}</li>
          <li>{t('aiPrincipals.connect.gemini.needsSettings', 'Gemini in English, with its History setting on.')}</li>
        </ul>
      </div>

      <ol className="space-y-5">
        <Step n={1} title={t('aiPrincipals.connect.gemini.open', 'Open Gemini’s Connected Apps page')}>
          <Button asChild className="h-auto min-h-10 gap-2 whitespace-normal py-2 leading-normal">
            <a
              href={signIn.openUrl}
              target="_blank"
              rel="noopener noreferrer"
              onClick={() => void navigator.clipboard?.writeText(url).catch(copyError)}
            >
              <IconExternalLink size={16} className="shrink-0" />
              {t('aiPrincipals.connect.signIn.open', 'Copy the address and open {app}', { app })}
            </a>
          </Button>
          <p className="pt-1 text-xs text-muted-foreground">
            {t('aiPrincipals.connect.gemini.browser', 'On a phone, use the browser. If the Gemini app opens instead, hold the button and open the link in a new tab.')}
          </p>
        </Step>
        <Step n={2} title={t('aiPrincipals.connect.gemini.add', 'Add Whity there')}>
          <p className="text-sm text-muted-foreground">
            {t('aiPrincipals.connect.gemini.addHelp', 'Under “{section}”, choose “{add}”, paste this address and choose “{next}”.', {
              section: 'Custom apps',
              add: 'Add a custom app',
              next: 'Next',
            })}
          </p>
          <CopyBlock
            value={url}
            copyLabel={t('aiPrincipals.connect.copy', 'Copy')}
            copiedLabel={t('aiPrincipals.connect.copied', 'Copied')}
            onCopy={(copied) => {
              if (!copied) copyError();
            }}
          />
        </Step>
        <Step n={3} title={t('aiPrincipals.connect.signIn.workspace', 'Sign in and choose the workspace')}>
          <p className="text-sm text-muted-foreground">
            {t('aiPrincipals.connect.signIn.workspaceHelp', '{app} works in the one workspace you choose, as you. It can do there what you can, and nothing more.', { app })}
          </p>
        </Step>
      </ol>
    </div>
  );
}

function Step({ n, title, children }: { n: number; title: string; children: React.ReactNode }) {
  return (
    <li className="flex gap-3">
      <span aria-hidden className="flex size-6 shrink-0 items-center justify-center rounded-full bg-muted text-xs font-semibold">
        {n}
      </span>
      <div className="min-w-0 flex-1 space-y-2">
        <h3 className="text-sm font-semibold">{title}</h3>
        {children}
      </div>
    </li>
  );
}

/**
 * The workspace the app signed in to since this opened, or null while waiting.
 * The server counts sign-ins per workspace; whichever count moves past what it
 * was at the start is the one.
 */
export function useSignInConnection(app: string | null): McpSignInWorkspace | null {
  const [connected, setConnected] = useState<{ app: string; workspace: McpSignInWorkspace } | null>(null);
  const done = connected !== null && connected.app === app;

  useEffect(() => {
    if (app === null || done) return;
    let cancelled = false;
    let before: Map<number, number> | null = null;
    const look = async () => {
      try {
        const response = await apiFetch(`/api/v1/mcp/connect/sign-ins/${app}`);
        if (!response.ok || cancelled) return;
        const { workspaces } = (await response.json()) as { workspaces: McpSignInWorkspace[] };
        if (cancelled) return;
        if (before === null) {
          before = new Map(workspaces.map((w) => [w.id, w.count]));
          return;
        }
        for (const workspace of workspaces) {
          if (workspace.count > (before.get(workspace.id) ?? 0)) {
            setConnected({ app, workspace });
            return;
          }
          // The server forgets counts after an hour: follow it down, so the next sign-in still shows.
          before.set(workspace.id, workspace.count);
        }
      } catch {
        // A missed look is retried on the next tick.
      }
    };
    void look();
    const interval = setInterval(() => void look(), POLL_MS);
    return () => {
      cancelled = true;
      clearInterval(interval);
    };
  }, [app, done]);

  return done ? connected.workspace : null;
}

export function SignInConnected({ app, workspace }: { app: string; workspace: string }) {
  const t = useTranslation('admin');
  return (
    <Alert variant="success">
      <IconCircleCheck />
      <AlertTitle>{t('aiPrincipals.connect.signIn.connected', '{app} is connected to {workspace}', { app, workspace })}</AlertTitle>
      <AlertDescription>
        {t('aiPrincipals.connect.gemini.use', 'It now works in the Gemini app on your phone too. Type @ in a message and pick Whity.')}
      </AlertDescription>
    </Alert>
  );
}
