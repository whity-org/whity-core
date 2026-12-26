import { useTranslation, type TranslateFn } from '@whity/features/i18n';

/** What Settings › Printers shares between its page and its sheets (WHIT-2155). */

/** These screens' words live in the `admin` domain. */
export function usePrintersTranslation(): TranslateFn {
  const t = useTranslation('admin');
  return t;
}

export type PrinterKind = 'document' | 'receipt' | 'label';
export type JobState = 'waiting' | 'sending' | 'sent' | 'failed' | 'unknown' | 'expired' | 'cancelled';

/** The labels a label printer holds, and how it prints them. */
export interface LabelSettings {
  width_mm: number;
  height_mm: number;
  print_width_mm: number;
  move_right_mm: number;
  move_down_mm: number;
  between: 'gap' | 'mark' | 'nothing';
  between_mm: number;
  dpi: 203 | 300;
  darkness: number;
  speed: number;
  turned: boolean;
}

/** What core starts from (`LabelSettings::USUAL`), for a printer that was something else. */
export const USUAL_LABEL: LabelSettings = {
  width_mm: 50, height_mm: 30, print_width_mm: 76, move_right_mm: 0, move_down_mm: 0, between: 'gap', between_mm: 2, dpi: 203, darkness: 8, speed: 3, turned: false,
};

export interface ManagedPrinter {
  id: number;
  name: string | null;
  system_name: string;
  kind: PrinterKind;
  on: boolean;
  missing: boolean;
  role_ids: number[];
  /** The plugins that may use it, by key. An older core leaves it out. */
  plugins?: string[];
  max_copies: number;
  label?: LabelSettings | null;
}

export interface PrintComputer {
  id: number;
  name: string;
  status: 'waiting' | 'online' | 'offline';
  check_number: string | null;
  platform: string;
  version: string;
  last_seen_at: string | null;
  created_at: string;
  printers: ManagedPrinter[];
}

export interface PrintJob {
  id: number;
  printer_id: number;
  printer: string;
  computer: string;
  kind: 'test' | PrinterKind;
  copies: number;
  state: JobState;
  reason: string | null;
  created_at: string;
  ended_at: string | null;
}

export interface PrintRole {
  id: number;
  name: string;
  can_print: boolean;
}

/** A plugin that prints receipts or labels. */
export interface PrintPlugin {
  key: string;
  name: { en: string; ar: string };
}

export interface PrintingOverview {
  on: boolean;
  computers: PrintComputer[];
  jobs: PrintJob[];
  roles: PrintRole[];
  plugins?: PrintPlugin[];
}

export const KINDS: PrinterKind[] = ['document', 'receipt', 'label'];

export function kindText(kind: PrintJob['kind'], t: TranslateFn): string {
  switch (kind) {
    case 'document':
      return t('printers.kind.document', 'Documents');
    case 'receipt':
      return t('printers.kind.receipt', 'Receipts');
    case 'label':
      return t('printers.kind.label', 'Labels');
    default:
      return t('printers.kind.test', 'Test print');
  }
}

/** A check number the way it is read out: 123 456. */
export function spaced(number: string): string {
  return `${number.slice(0, 3)} ${number.slice(3)}`;
}

/** Whether a job may still change by itself. */
export function isOpen(job: PrintJob): boolean {
  return job.state === 'waiting' || job.state === 'sending';
}

/**
 * How a print went, in one line. Never "printed": the computer only knows that
 * it passed it to the printer.
 */
export function stateText(job: Pick<PrintJob, 'state' | 'reason'>, t: TranslateFn): string {
  switch (job.state) {
    case 'waiting':
      return t('printers.job.waiting', 'Waiting for the computer');
    case 'sending':
      return t('printers.job.sending', 'Sending to the printer');
    case 'sent':
      return t('printers.job.sent', 'Sent to the printer');
    case 'unknown':
      return t('printers.job.unknown', 'May have printed. Check the printer.');
    case 'expired':
      return t('printers.job.expired', 'Not printed: the computer was offline');
    case 'cancelled':
      return t('printers.job.cancelled', 'Cancelled');
    default:
      return failedText(job.reason, t);
  }
}

function failedText(reason: string | null, t: TranslateFn): string {
  switch (reason) {
    case 'printer_missing':
      return t('printers.job.failed.missing', 'Not printed: the computer can’t find the printer');
    case 'printer_not_allowed':
      return t('printers.job.failed.notAllowed', 'Not printed: this printer is turned off');
    case 'printer_refused':
      return t('printers.job.failed.refused', 'Not printed: the printer didn’t take it. Check its paper and cable.');
    case 'wrong_mode':
      return t('printers.job.failed.wrongMode', 'Not printed: the printer is set to something else, such as labels instead of receipts');
    case 'not_supported':
      return t('printers.job.failed.notSupported', 'Not printed: the program on the computer can’t print this yet');
    default:
      return t('printers.job.failed', 'Not printed');
  }
}
