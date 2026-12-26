/** Whether this browser shows a PDF inside a page: a phone opens it by itself. */
export function readsPdfHere(): boolean {
  return navigator.pdfViewerEnabled === true && window.matchMedia('(min-width: 48rem)').matches;
}

/** Opens the browser's print dialog for a PDF, without leaving the page. */
export function printPdf(pdf: Blob): void {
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
