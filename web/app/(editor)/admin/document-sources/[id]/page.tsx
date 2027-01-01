'use client';

import { use, useEffect, useMemo, useState } from 'react';
import { useRouter } from 'next/navigation';
import { DocumentEditorScreen } from '@whity/features/document-editor';
import { useTranslation } from '@whity/features/i18n';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useAuth } from '@/lib/auth-context';
import { api } from '@/lib/api/client';
import { DOCUMENTS_COMMENT, DOCUMENTS_ISSUE, DOCUMENTS_PUBLISH, DOCUMENTS_SUGGEST, DOCUMENTS_WRITE } from '@/lib/capabilities';
import { issueHref } from '@/lib/documents/issue';
import { documentSourcesSaying } from '@/lib/documents/sources';
import { ReportInEditor } from '@/components/problem-reports/report-problem';
import { usePaperRefusal } from '@/components/documents/use-paper-refusal';

/**
 * A document in the block editor, full-screen in the `(editor)` route group:
 * the editor's own header carries Back. People without documents:write
 * suggest (documents:suggest, E.10) or read; documents:comment comments in
 * any mode (M5).
 *
 * `?issue=1` opens it in issuing mode (editor M4c): a template shows its
 * published version with the record's values and Issue; a letter made by
 * "Edit before issuing" edits with the preview on. `&record=type:id` is the
 * record to issue for. Issuing needs documents:issue; without it the page
 * opens as usual.
 */
export default function DocumentSourcePage({
  params,
  searchParams,
}: {
  params: Promise<{ id: string }>;
  searchParams: Promise<Record<string, string | string[] | undefined>>;
}) {
  const { id } = use(params);
  const query = use(searchParams);
  const router = useRouter();
  const t = useTranslation('documents');
  const refused = usePaperRefusal();
  const adapter = useMemo(() => documentSourcesSaying(refused), [refused]);
  const { hasPermission } = useCapabilities();
  const { user } = useAuth();
  // Where Back goes and what the path says depends on what the document is: a
  // template belongs to Templates, a note or wiki page to Notes and wiki.
  const [kind, setKind] = useState<string | null>(null);
  useEffect(() => {
    let live = true;
    void (async () => {
      try {
        const { data: body, response } = await api.GET('/api/v1/document-sources/{id}', { params: { path: { id: Number(id) } } });
        if (!response.ok) return;
        const doc = body as { data?: { kind?: string } } | undefined;
        if (live) setKind(doc?.data?.kind ?? null);
      } catch {
        // the path just keeps its default
      }
    })();
    return () => {
      live = false;
    };
  }, [id]);
  const isTemplate = kind === 'template' || kind === 'label' || kind === 'letter' || kind === 'report';
  // Your own cards say "You"; the id matches the actor the server sends.
  const me = useMemo(() => (user ? { kind: 'person' as const, id: String(user.id), name: user.email } : undefined), [user]);

  const issuing = query.issue === '1' && hasPermission(DOCUMENTS_ISSUE);
  const record = typeof query.record === 'string' && query.record !== '' ? query.record : null;

  return (
    <DocumentEditorScreen
      // A different mode is a different screen: remount rather than carry state over.
      key={issuing ? 'issue' : 'edit'}
      id={id}
      adapter={adapter}
      canEdit={hasPermission(DOCUMENTS_WRITE)}
      canSuggest={hasPermission(DOCUMENTS_SUGGEST)}
      canComment={hasPermission(DOCUMENTS_COMMENT)}
      // E.22: the workspace library is managed with documents:publish until documents:library:manage exists.
      canManageLibrary={hasPermission(DOCUMENTS_PUBLISH)}
      me={me}
      headerActions={<ReportInEditor />}
      onBack={() => (issuing ? router.push('/admin/document-library') : router.push(isTemplate ? '/admin/document-templates' : '/admin/document-sources'))}
      path={
        issuing
          ? t('blockEditor.issue.path', 'New document')
          : isTemplate
            ? t('blockEditor.path.templates', 'Templates')
            : t('blockEditor.list.title', 'Notes and wiki')
      }
      issue={
        issuing
          ? {
              record,
              onIssued: (documentId) => router.push(`/admin/document-library/${documentId}`),
              onEditCopy: (copyId, copyRecord) => router.push(issueHref(copyId, copyRecord)),
            }
          : undefined
      }
    />
  );
}
