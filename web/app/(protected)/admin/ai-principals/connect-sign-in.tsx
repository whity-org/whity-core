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
          <li>{t('aiPrincipals.connect.gemini.needsComputer', 'A computer. Google lets you add custom apps only on gemini.google.com in a browser, not in the Gemini app. Once added, {product} works in the Gemini app on your phone too.')}</li>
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
            {t('aiPrincipals.connect.gemini.computer', 'Do this on a computer. On a phone the link opens the Gemini app, which has no place to add custom apps.')}
          </p>
        </Step>
        <Step n={2} title={t('aiPrincipals.connect.gemini.add', 'Add {product} there')}>
          <p className="text-sm text-muted-foreground">
            {t('aiPrincipals.connect.gemini.addPath', 'If the page doesn’t open on its own: at the bottom, open “{settings}”, then “{connected}”. If you don’t see it, open “{intelligence}” first.', {
              settings: 'Settings',
              connected: 'Connected Apps',
              intelligence: 'Personal Intelligence',
            })}
          </p>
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
        <Step n={3} title={t('aiPrincipals.connect.signIn.workspaces', 'Sign in and choose your workspaces')}>
          <p className="text-sm text-muted-foreground">
            {t('aiPrincipals.connect.signIn.workspacesHelp', 'Choose “All my workspaces” to use every workspace you belong to through this one connection, or pick the ones you want. {app} works as you: it can do what you can, and nothing more.', { app })}
          </p>
          <p className="text-sm text-muted-foreground">
            {t('aiPrincipals.connect.signIn.asksFirst', 'It asks you before it changes anything. You choose where it asks, in its chat or in {product}, on the Connected AI apps page.')}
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

/** What the app signed in to: one workspace, or all of the person's (WHIT-1532). */
export type McpSignInTarget = McpSignInWorkspace | { all: true };

/**
 * The workspace the app signed in to since this opened, or null while waiting.
 * The server counts sign-ins per workspace, and once for an app connected to
 * all of them; whichever count moves past what it was at the start is the one.
 */
export function useSignInConnection(app: string | null): McpSignInTarget | null {
  const [connected, setConnected] = useState<{ app: string; workspace: McpSignInTarget } | null>(null);
  const done = connected !== null && connected.app === app;

  useEffect(() => {
    if (app === null || done) return;
    let cancelled = false;
    let before: Map<number, number> | null = null;
    let allBefore = 0;
    const look = async () => {
      try {
        const response = await apiFetch(`/api/v1/mcp/connect/sign-ins/${app}`);
        if (!response.ok || cancelled) return;
        const body = (await response.json()) as { workspaces: McpSignInWorkspace[]; all?: number };
        const { workspaces } = body;
        // Absent on a server from before WHIT-1532.
        const all = typeof body.all === 'number' ? body.all : 0;
        if (cancelled) return;
        if (before === null) {
          before = new Map(workspaces.map((w) => [w.id, w.count]));
          allBefore = all;
          return;
        }
        if (all > allBefore) {
          setConnected({ app, workspace: { all: true } });
          return;
        }
        allBefore = all;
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

/** `workspace` is the workspace's name, or null when the app is connected to all of them (WHIT-1532). */
export function SignInConnected({ app, workspace }: { app: string; workspace: string | null }) {
  const t = useTranslation('admin');
  return (
    <Alert variant="success">
      <IconCircleCheck />
      <AlertTitle>
        {workspace === null
          ? t('aiPrincipals.connect.signIn.connectedAll', '{app} is connected to all your workspaces', { app })
          : t('aiPrincipals.connect.signIn.connected', '{app} is connected to {workspace}', { app, workspace })}
      </AlertTitle>
      <AlertDescription>
        {t('aiPrincipals.connect.gemini.use', 'It now works in the Gemini app on your phone too. Type @ in a message and pick {product}.')}
        {workspace === null && (
          <>
            {' '}
            {t('aiPrincipals.connect.signIn.useAll', 'Tell it which workspace to work in, or ask it to list your workspaces. It remembers your choice.')}
          </>
        )}
      </AlertDescription>
    </Alert>
  );
}
