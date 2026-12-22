/**
 * Whether the server refused a change of role or permission because it would
 * leave nobody to handle reported messages while private chats are on.
 */
export function isLastReportHandler(body: unknown): boolean {
  return (body as { details?: { reason?: unknown } } | null | undefined)?.details?.reason === 'last_report_handler';
}
