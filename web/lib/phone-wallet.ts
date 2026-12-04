/**
 * Which of a business's wallets this device can add a card to (WHIT-1525).
 * Apple Wallet opens on an iPhone, iPad or Mac; Google Wallet on the rest, also
 * on a computer, where the card is saved to the person's Google account.
 */
export type PhoneWallet = 'apple' | 'google';

export function walletsHere(wallets: readonly PhoneWallet[]): { here: PhoneWallet[]; onPhone: boolean } {
  const ua = typeof navigator === 'undefined' ? '' : navigator.userAgent;
  const mac = /Macintosh/.test(ua);
  const iphone = /iPhone|iPad|iPod/.test(ua) || (mac && navigator.maxTouchPoints > 1);
  const here = wallets.filter((w) => (w === 'apple' ? iphone || mac : !iphone));
  return { here, onPhone: iphone || /Android|Mobile/.test(ua) };
}
