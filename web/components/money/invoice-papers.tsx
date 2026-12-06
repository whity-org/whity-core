'use client';

/**
 * Printing and sending a sales invoice (WHIT-1542).
 *
 * - Print or download: the invoice printed from the workspace's own template,
 *   in the workspace's brand, in English, in Arabic or in both. The language is
 *   the paper's, not the screen's: an English screen can print an Arabic
 *   invoice for a customer who reads Arabic. A credit note prints the same way.
 * - Send by email: to the customer's address, which can be changed first, with
 *   the PDF attached and one button that opens it in their customer area. Each
 *   send is listed under the invoice.
 *
 * On a server that makes no PDFs the copy is still kept in Documents and the
 * toast says so.
 */

import { useState } from 'react';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@whity/ui/dropdown-menu';
import { Icon } from '@whity/ui/icon';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { accountingApi, accountingErrorText, saveFile, type Invoice, type InvoicePaperLanguage, type InvoiceSends } from '@/lib/accounting/api';

const LANGUAGES: InvoicePaperLanguage[] = ['en', 'ar', 'both'];

function useLanguageLabel(): (lang: InvoicePaperLanguage) => string {
  const t = useTranslation('admin');
  return (lang) =>
    lang === 'ar'
      ? t('money.papers.arabic', 'In Arabic')
      : lang === 'both'
        ? t('money.papers.both', 'In English and Arabic')
        : t('money.papers.english', 'In English');
}

/** Opens the browser's print dialog for a PDF, without leaving the page. */
function printPdf(pdf: Blob): void {
  const url = URL.createObjectURL(pdf);
  const frame = document.createElement('iframe');
  frame.style.position = 'fixed';
  frame.style.inlineSize = '0';
  frame.style.blockSize = '0';
  frame.style.border = '0';
  frame.src = url;
  frame.onload = () => {
    frame.contentWindow?.focus();
    frame.contentWindow?.print();
    window.setTimeout(() => {
      frame.remove();
      URL.revokeObjectURL(url);
    }, 60_000);
  };
  document.body.appendChild(frame);
}

/** Print or download, in a language: an outline button with a menu. */
export function InvoicePrintMenu({ invoice }: { invoice: Invoice }) {
  const t = useTranslation('admin');
  const toast = useToast();
  const languageLabel = useLanguageLabel();
  const [busy, setBusy] = useState(false);
  const fileName = invoice.number ?? `invoice-${invoice.id}`;

  const run = async (lang: InvoicePaperLanguage, how: 'print' | 'download') => {
    setBusy(true);
    try {
      const pdf = await accountingApi.printInvoice(invoice.id, lang);
      if (pdf === null) {
        toast.addToast(t('money.papers.noPdf', 'Kept as a document. This server makes no PDFs, so there is nothing to print.'), 'info');
        return;
      }
      if (how === 'print') {
        printPdf(pdf);
      } else {
        saveFile(pdf, `${fileName}${lang === 'en' ? '' : `-${lang}`}.pdf`);
      }
    } catch (error) {
      toast.addToast(accountingErrorText(error), 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button variant="outline" loading={busy} disabled={busy} data-testid="invoice-print">
          <Icon name="print" />
          {t('money.papers.print', 'Print or download')}
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        <DropdownMenuLabel>{t('money.papers.printLabel', 'Print')}</DropdownMenuLabel>
        {LANGUAGES.map((lang) => (
          <DropdownMenuItem key={`print-${lang}`} onClick={() => void run(lang, 'print')} data-testid={`invoice-print-${lang}`}>
            {languageLabel(lang)}
          </DropdownMenuItem>
        ))}
        <DropdownMenuSeparator />
        <DropdownMenuLabel>{t('money.papers.downloadLabel', 'Download PDF')}</DropdownMenuLabel>
        {LANGUAGES.map((lang) => (
          <DropdownMenuItem key={`download-${lang}`} onClick={() => void run(lang, 'download')} data-testid={`invoice-download-${lang}`}>
            {languageLabel(lang)}
          </DropdownMenuItem>
        ))}
      </DropdownMenuContent>
    </DropdownMenu>
  );
}

/** The outline button that opens the send dialog. */
export function InvoiceSendButton({ onClick }: { onClick: () => void }) {
  const t = useTranslation('admin');
  return (
    <Button variant="outline" onClick={onClick} data-testid="invoice-send">
      <Icon name="mail" />
      {t('money.papers.send', 'Send by email')}
    </Button>
  );
}

/** Send the invoice by email: the address (the customer's, changeable) and the language. */
export function InvoiceSendDialog({
  invoice,
  sends,
  onOpenChange,
  onSent,
}: {
  invoice: Invoice;
  sends: InvoiceSends | null;
  onOpenChange: (open: boolean) => void;
  onSent: (to: string) => void;
}) {
  const t = useTranslation('admin');
  const languageLabel = useLanguageLabel();
  const [to, setTo] = useState(sends?.suggested_to ?? '');
  const startLang = sends?.language === 'ar' ? 'ar' : 'en';
  const [lang, setLang] = useState<InvoicePaperLanguage>(startLang);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const submit = async () => {
    const address = to.trim();
    if (address === '' || !address.includes('@')) {
      setProblem(t('money.papers.badAddress', 'Give an email address to send it to.'));
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      await accountingApi.sendInvoice(invoice.id, { to: address, lang });
      onSent(address);
    } catch (error) {
      setProblem(accountingErrorText(error));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="invoice-send-dialog">
        <DialogHeader>
          <DialogTitle>{t('money.papers.sendTitle', 'Send invoice {number}', { number: invoice.number ?? '' })}</DialogTitle>
          <DialogDescription>
            {t('money.papers.sendHint', 'The email has the invoice as a PDF and a button that opens it in their customer area, when you have one.')}
          </DialogDescription>
        </DialogHeader>
        <Input
          id="invoice-send-to"
          type="email"
          dir="ltr"
          autoComplete="off"
          label={t('money.papers.to', 'Send to')}
          value={to}
          onChange={(e) => setTo(e.target.value)}
          data-testid="invoice-send-to"
        />
        <fieldset className="space-y-2">
          <legend className="mb-1 text-sm font-medium">{t('money.papers.language', 'Language of the email and the PDF')}</legend>
          <RadioGroup value={lang} onValueChange={(v) => setLang(v as InvoicePaperLanguage)} className="space-y-2">
            {LANGUAGES.map((l) => (
              <label key={l} className="flex items-center gap-2 text-sm">
                <RadioGroupItem value={l} data-testid={`invoice-send-lang-${l}`} />
                {languageLabel(l)}
              </label>
            ))}
          </RadioGroup>
        </fieldset>
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button loading={busy} onClick={() => void submit()} data-testid="invoice-send-confirm">
            <Icon name="send" />
            {t('money.papers.sendConfirm', 'Send')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** Who the invoice was sent to, newest first; nothing when it was never sent. */
export function InvoiceSendsSection({ sends }: { sends: InvoiceSends | null }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const languageLabel = useLanguageLabel();
  const rows = sends?.sends ?? [];
  if (rows.length === 0) return null;

  return (
    <section className="space-y-2 rounded-lg border border-border p-5" data-testid="invoice-sends">
      <h2 className="font-semibold">{t('money.papers.sentHeading', 'Sent by email')}</h2>
      <ul className="divide-y divide-border">
        {rows.map((s) => (
          <li key={s.id} className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-2 text-sm">
            <span dir="ltr" className="font-medium">
              {s.sent_to}
            </span>
            <span className="text-muted-foreground">
              {[
                dates.dateTime(s.sent_at) ?? '',
                languageLabel(s.language === 'ar' || s.language === 'both' ? s.language : 'en'),
                s.by_agent
                  ? t('money.papers.byAgent', 'Proposed by an agent, approved by {name}', { name: s.sent_by_name ?? '' })
                  : s.sent_by_name
                    ? t('money.papers.by', 'By {name}', { name: s.sent_by_name })
                    : '',
                s.attached ? '' : t('money.papers.noAttachment', 'Without the PDF'),
              ]
                .filter((part) => part !== '')
                .join(' · ')}
            </span>
          </li>
        ))}
      </ul>
    </section>
  );
}

/** The sends of one invoice, loaded only when it can have any. */
export function useInvoiceSends(invoice: Invoice | null, enabled: boolean) {
  return useFetch(() => (invoice && enabled ? accountingApi.invoiceSends(invoice.id) : Promise.resolve(null)), [invoice?.id, enabled]);
}
