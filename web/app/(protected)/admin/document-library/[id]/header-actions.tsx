'use client';

/**
 * The record's header actions (A30): Download PDF and Print as buttons, and a
 * ⋯ menu that holds the rare ones: Add to a collection, Add a finished PDF (one made
 * outside Whity, which becomes the newest version) and Withdraw this document.
 * Withdrawing asks first (tier 2): it cannot be undone. A withdrawn document keeps
 * Download and Print, because the record is kept and someone may need the paper.
 *
 * The PDF is fetched through `apiFetch` because its address is an API path that
 * needs the session; a plain link would arrive without it. The current version
 * is the newest artifact (`artifacts` is newest first).
 */

import { useCallback, useRef, useState } from 'react';
import { IconDots, IconDownload, IconFileUpload, IconFolderPlus, IconLock, IconPrinter } from '@tabler/icons-react';
import { useTranslation } from '@whity/features/i18n';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@whity/ui/dropdown-menu';
import { api, apiFetch } from '@/lib/api/client';
import { DiscussInChat, recordLink } from '@/components/chat/discuss-in-chat';
import { PrintSheet, printersForDocuments, type UsablePrinter } from '@/components/print-sheet';
import { useToast } from '@/lib/toast-context';
import { useCapabilities } from '@/hooks/useCapabilities';
import { DOCUMENTS_ISSUE, DOCUMENTS_WITHDRAW, PRINTERS_PRINT } from '@/lib/capabilities';

import { FileIntoCollectionDialog } from '../collection-dialogs';
import type { DocumentCollection } from '../types';
import type { DocumentRecord } from './types';

export interface DocumentHeaderActionsProps {
  record: DocumentRecord;
  onWithdrawn: () => void;
  /** A PDF was added as the newest version. */
  onFileAdded: () => void;
}

/** A file name the browser will accept: the title with path characters removed. */
function pdfName(title: string): string {
  const cleaned = title.replace(/[\\/:*?"<>|]+/g, ' ').trim();
  return `${cleaned === '' ? 'document' : cleaned}.pdf`;
}

export function DocumentHeaderActions({ record, onWithdrawn, onFileAdded }: DocumentHeaderActionsProps) {
  const t = useTranslation('documents');
  const { addToast } = useToast();
  const current = record.artifacts[0] ?? null;

  const [busy, setBusy] = useState<'download' | 'print' | null>(null);
  const [printers, setPrinters] = useState<UsablePrinter[]>([]);
  const [filing, setFiling] = useState(false);
  const [collections, setCollections] = useState<DocumentCollection[]>([]);
  const [filedIn, setFiledIn] = useState<number[]>(record.collection_ids ?? []);
  const [filingBusy, setFilingBusy] = useState(false);
  const [withdrawing, setWithdrawing] = useState(false);
  const { has } = useCapabilities();
  const canWithdraw = has(DOCUMENTS_WITHDRAW) && (record.withdrawn_at ?? null) === null;
  const canAddFile = has(DOCUMENTS_ISSUE) && (record.withdrawn_at ?? null) === null;
  const fileInput = useRef<HTMLInputElement>(null);
  const [finished, setFinished] = useState<File | null>(null);

  const fetchPdf = useCallback(async (): Promise<Blob> => {
    if (current === null) throw new Error('no artifact');
    // The address comes from the server's own record, so it is not a spec path.
    const response = await apiFetch(current.content_url);
    if (!response.ok) throw new Error(t('record.actions.error', 'The PDF could not be fetched'));
    return response.blob();
  }, [current, t]);

  const download = useCallback(async () => {
    setBusy('download');
    try {
      const url = URL.createObjectURL(await fetchPdf());
      const link = window.document.createElement('a');
      link.href = url;
      link.download = pdfName(record.title);
      link.click();
      setTimeout(() => URL.revokeObjectURL(url), 10_000);
    } catch (error) {
      addToast(error instanceof Error ? error.message : String(error), 'error');
    } finally {
      setBusy(null);
    }
  }, [addToast, fetchPdf, record.title]);

  const print = useCallback(async () => {
    setBusy('print');
    try {
      const url = URL.createObjectURL(await fetchPdf());
      const frame = window.document.createElement('iframe');
      frame.style.cssText = 'position:fixed;inset-inline-end:0;bottom:0;width:0;height:0;border:0';
      frame.src = url;
      frame.onload = () => {
        frame.contentWindow?.focus();
        frame.contentWindow?.print();
        setTimeout(() => {
          frame.remove();
          URL.revokeObjectURL(url);
        }, 60_000);
      };
      window.document.body.appendChild(frame);
    } catch (error) {
      addToast(error instanceof Error ? error.message : String(error), 'error');
    } finally {
      setBusy(null);
    }
  }, [addToast, fetchPdf]);

  /** The workspace's printers when there are any (WHIT-2155), else the browser's print window. */
  const startPrint = useCallback(async () => {
    if (has(PRINTERS_PRINT)) {
      setBusy('print');
      const found = await printersForDocuments();
      setBusy(null);
      if (found.length > 0) {
        setPrinters(found);
        return;
      }
    }
    await print();
  }, [has, print]);

  const openFiling = useCallback(async () => {
    setFiling(true);
    try {
      const { data, response } = await api.GET('/api/v1/document-collections');
      if (!response.ok) throw new Error(t('organizer.error.collections', 'Failed to load your collections'));
      const body = data as unknown as { data?: DocumentCollection[] };
      setCollections(body.data ?? []);
    } catch (error) {
      setFiling(false);
      addToast(error instanceof Error ? error.message : String(error), 'error');
    }
  }, [addToast, t]);

  const toggle = useCallback(
    async (collectionId: number, next: boolean) => {
      setFilingBusy(true);
      try {
        const params = { params: { path: { id: collectionId, documentId: record.id } } };
        const { response } = next
          ? await api.PUT('/api/v1/document-collections/{id}/documents/{documentId}', params)
          : await api.DELETE('/api/v1/document-collections/{id}/documents/{documentId}', params);
        if (!response.ok) {
          throw new Error(
            t('organizer.error.file', 'Failed to change what this document is filed in')
          );
        }
        setFiledIn((ids) => (next ? [...ids, collectionId] : ids.filter((id) => id !== collectionId)));
      } catch (error) {
        addToast(error instanceof Error ? error.message : String(error), 'error');
      } finally {
        setFilingBusy(false);
      }
    },
    [addToast, record.id, t]
  );

  const withdraw = useCallback(async () => {
    const { response } = await api.POST('/api/v1/documents/{id}/withdraw', {
      params: { path: { id: record.id } },
    });
    if (!response.ok) {
      addToast(t('record.withdraw.error', 'The document could not be withdrawn'), 'error');
      return;
    }
    addToast(t('record.withdraw.done', 'The document was withdrawn'), 'success');
    onWithdrawn();
  }, [addToast, onWithdrawn, record.id, t]);

  const addFinished = useCallback(async () => {
    if (finished === null) return;
    const body = new FormData();
    body.append('file', finished);
    // The generated client types a multipart body as JSON, so this goes through `apiFetch`.
    const response = await apiFetch(`/api/v1/documents/${record.id}/files`, { method: 'POST', body });
    if (!response.ok) {
      const answer = (await response.json().catch(() => null)) as { details?: { code?: string } } | null;
      const code = answer?.details?.code;
      addToast(
        code === 'signed'
          ? t('record.addFile.signed', 'This document is signed, so its file cannot be changed.')
          : code === 'revised'
            ? t('record.addFile.revised', 'A later revision replaced this document. Add the file to that one.')
            : code === 'reviewed'
              ? t('record.addFile.reviewed', 'This document is in review or already approved, so its file cannot be changed.')
            : response.status === 422
              ? t('record.addFile.refused', 'Choose a PDF of at most 10 MB.')
              : t('record.addFile.error', 'The PDF could not be added. Please try again.'),
        'error'
      );
      return;
    }
    addToast(t('record.addFile.done', 'The PDF was added'), 'success');
    onFileAdded();
  }, [addToast, finished, onFileAdded, record.id, t]);

  const noFile = t('record.actions.noFile', 'Nothing has been rendered from this document yet');

  return (
    <div className="flex flex-wrap items-center gap-2" data-testid="document-record-actions">
      <Button
        variant="outline"
        disabled={current === null || busy !== null}
        title={current === null ? noFile : undefined}
        onClick={() => void download()}
      >
        <IconDownload className="size-4 me-1" aria-hidden />
        {t('record.actions.download', 'Download PDF')}
      </Button>
      <Button
        variant="outline"
        disabled={current === null || busy !== null}
        title={current === null ? noFile : undefined}
        onClick={() => void startPrint()}
      >
        <IconPrinter className="size-4 me-1" aria-hidden />
        {t('record.actions.print', 'Print')}
      </Button>
      <DiscussInChat link={recordLink('document', record.id, record.title)} />
      <DropdownMenu>
        <DropdownMenuTrigger asChild>
          <Button variant="outline" aria-label={t('record.actions.more', 'More actions')}>
            <IconDots className="size-4" aria-hidden />
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end">
          <DropdownMenuItem onSelect={() => void openFiling()}>
            <IconFolderPlus className="size-4 me-2" aria-hidden />
            {t('organizer.table.fileInto', 'Add to collection…')}
          </DropdownMenuItem>
          {canAddFile && (
            <DropdownMenuItem onSelect={() => fileInput.current?.click()}>
              <IconFileUpload className="size-4 me-2" aria-hidden />
              {t('record.addFile.action', 'Add a finished PDF…')}
            </DropdownMenuItem>
          )}
          {canWithdraw && (
            <DropdownMenuItem variant="destructive" onSelect={() => setWithdrawing(true)}>
              <IconLock className="size-4 me-2" aria-hidden />
              {t('record.withdraw.action', 'Withdraw this document')}
            </DropdownMenuItem>
          )}
        </DropdownMenuContent>
      </DropdownMenu>

      <input
        ref={fileInput}
        type="file"
        accept="application/pdf,.pdf"
        className="hidden"
        aria-label={t('record.addFile.action', 'Add a finished PDF…')}
        data-testid="document-finished-pdf"
        onChange={(event) => {
          setFinished(event.target.files?.[0] ?? null);
          event.target.value = '';
        }}
      />
      {printers.length > 0 && (
        <PrintSheet
          documentId={record.id}
          title={record.title}
          printers={printers}
          onClose={() => setPrinters([])}
          onBrowserPrint={() => {
            setPrinters([]);
            void print();
          }}
        />
      )}
      <ConfirmAction
        open={finished !== null}
        onOpenChange={(open) => {
          if (!open) setFinished(null);
        }}
        title={t('record.addFile.title', 'Add {file}?', { file: finished?.name ?? '' })}
        description={t(
          'record.addFile.consequence',
          'It becomes the newest version of this document. Anyone who checks this file on the verification page is told it is the one you issued. Earlier versions are kept, and an added file cannot be removed.'
        )}
        confirmLabel={t('record.addFile.confirm', 'Add PDF')}
        cancelLabel={t('record.addFile.cancel', 'Cancel')}
        onConfirm={addFinished}
      />

      <ConfirmAction
        open={withdrawing}
        onOpenChange={setWithdrawing}
        title={t('record.withdraw.title', 'Withdraw {title}?', { title: record.title })}
        description={t(
          'record.withdraw.consequence',
          'Its printed codes stop confirming it, anyone waiting on it is no longer asked, and it cannot be sent on or corrected. The record and its history are kept. This cannot be undone.'
        )}
        confirmLabel={t('record.withdraw.confirm', 'Withdraw document')}
        cancelLabel={t('record.withdraw.cancel', 'Keep it')}
        onConfirm={withdraw}
      />

      <FileIntoCollectionDialog
        documentRow={filing ? { ...record, collection_ids: filedIn } : null}
        onClose={() => setFiling(false)}
        collections={collections}
        busy={filingBusy}
        onToggle={(id, next) => void toggle(id, next)}
        onCreateNew={() => setFiling(false)}
      />
    </div>
  );
}
