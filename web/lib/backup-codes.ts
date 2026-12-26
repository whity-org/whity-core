/** Save the backup codes as a file: the one time they are ever shown. */
export function downloadBackupCodes(codes: string[]): void {
  const element = document.createElement('a');
  element.setAttribute('href', 'data:text/plain;charset=utf-8,' + encodeURIComponent(codes.join('\n')));
  element.setAttribute('download', 'whity-backup-codes.txt');
  element.click();
}
