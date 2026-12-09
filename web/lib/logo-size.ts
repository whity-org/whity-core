/**
 * WHIT-1553: how tall a workspace's wide logo shows (`branding_logo_wide_size`).
 * The heights are size tokens in web/app/globals.css (`--logo-wide-h` and
 * `--logo-wide-h-sign-in`), chosen by `data-logo-size` on the page.
 */
export type LogoWideSize = 'standard' | 'large' | 'larger';

export const LOGO_WIDE_SIZES: readonly LogoWideSize[] = ['standard', 'large', 'larger'];

/** The wide logo's size, `standard` for anything the server did not send. */
export function parseLogoWideSize(value: unknown): LogoWideSize {
  return value === 'large' || value === 'larger' ? value : 'standard';
}
