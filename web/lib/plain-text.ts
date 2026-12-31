/** Letters only, without case, marks or the endings people mix up, so "احمد" finds "أحمد" and "جامعه" finds "جامعة". */
export function plain(text: string): string {
  return text.normalize('NFKD').replace(/[\p{M}\u0640]/gu, '').replace(/ة/g, 'ه').replace(/ى/g, 'ي').toLocaleLowerCase();
}

/** Whether every word somebody typed is in one of these texts. No words match everything. */
export function matches(words: string, texts: readonly (string | null | undefined)[]): boolean {
  const all = plain(texts.filter(Boolean).join(' '));
  return plain(words).split(/\s+/).every((word) => all.includes(word));
}
