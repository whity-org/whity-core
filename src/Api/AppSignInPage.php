<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Branding\BrandingService;
use Whity\Core\Response;
use Whity\Http\SecurityHeaders;

/**
 * How the server's own sign-in pages for apps look ({@see AppStartHandler},
 * {@see AppSignInHandler}): one card, the workspace's logo and colour, no
 * script, never in a frame, never kept. The page loads nothing but the logo.
 *
 * @phpstan-type Brand array{name: string, language: string, logo: ?string, logo_dark: ?string, light: array<string, string>, dark: array<string, string>}
 */
final class AppSignInPage
{
    /** Every page that may be sent with {@see SecurityHeaders::SCRIPTLESS_FORM_PAGE}. */
    public const PATHS = [AppSignInHandler::PAGE, AppStartHandler::START, AppStartHandler::PAGE];

    /** The ones whose form is posted without our header, with a check of its own. */
    public const FORMS = [AppSignInHandler::PAGE, AppStartHandler::PAGE];

    private function __construct()
    {
    }

    /**
     * The brand of the workspace an address stands for, or the server's own (0).
     *
     * @return Brand
     */
    public static function brand(BrandingService $branding, int $tenantId): array
    {
        $is = $branding->effective($tenantId);

        return [
            'name' => $is->siteName,
            'language' => str_starts_with($branding->mainLanguage($tenantId), 'ar') ? 'ar' : 'en',
            'logo' => self::ownPath($is->logoWideUrl ?? $is->logoSquareUrl),
            'logo_dark' => self::ownPath($is->logoWideUrl !== null ? $is->logoWideDarkUrl : $is->logoSquareDarkUrl),
            'light' => self::colours($is->theme['light'] ?? null),
            'dark' => self::colours($is->theme['dark'] ?? null),
        ];
    }

    /**
     * @param string $body HTML, with everything that was typed or stored already escaped
     * @param Brand|null $brand
     * @param array<string, string> $headers more headers, such as Retry-After
     */
    public static function render(string $language, string $title, string $body, int $status = 200, ?array $brand = null, array $headers = []): Response
    {
        // The web app's tokens (docs/design/handoff/web/tokens.css), written out: this page loads no style sheet.
        $style = ':root{color-scheme:light dark;--background:oklch(0.95 0 0);--foreground:oklch(0.145 0 0);--card:oklch(1 0 0);--primary:oklch(0.5 0.16 255);'
            . '--primary-foreground:#ffffff;--muted-foreground:oklch(0.52 0 0);--border:oklch(0.922 0 0);--destructive:#cc2827' . self::css($brand['light'] ?? []) . '}'
            . '@media (prefers-color-scheme:dark){:root{--background:oklch(0.145 0 0);--foreground:oklch(0.985 0 0);--card:oklch(0.205 0 0);--primary:oklch(0.7 0.15 255);'
            . '--primary-foreground:oklch(0.205 0 0);--muted-foreground:oklch(0.708 0 0);--border:oklch(1 0 0 / 0.1);--destructive:#f66d67' . self::css($brand['dark'] ?? []) . '}}'
            . '*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:16px;background:var(--background);color:var(--foreground);'
            . 'font:400 17px/1.6 "Noto Sans","Noto Sans Arabic",system-ui,sans-serif}'
            . 'main{width:100%;max-width:420px;padding:24px;background:var(--card);border:1px solid var(--border);border-radius:16px;overflow-wrap:anywhere}'
            . '.logo img{display:block;max-width:200px;max-height:44px;margin:0 0 20px}'
            . 'h1,h2{margin:0 0 12px;font-size:22px;line-height:1.3;font-weight:600}p{margin:0 0 16px}strong{font-weight:600}.who span,.note{color:var(--muted-foreground)}'
            . '.who{margin:0 0 16px;padding:12px 16px;border:1px solid var(--border);border-radius:12px;font-weight:600}.who span{display:block;font-size:15px;font-weight:400}'
            . '.problem{padding:12px 16px;color:var(--destructive);border:1px solid var(--destructive);border-radius:12px}'
            . 'form,.ways{display:grid;gap:12px;margin:0 0 16px}label{display:grid;gap:6px;font-weight:600}'
            . 'input{width:100%;min-height:52px;padding:0 14px;font:inherit;font-weight:400;color:var(--foreground);background:transparent;border:1px solid var(--muted-foreground);border-radius:11px}'
            . 'button,.button{display:grid;place-items:center;min-height:52px;padding:8px 16px;font:inherit;font-weight:600;text-align:center;text-decoration:none;color:var(--foreground);background:transparent;'
            . 'border:1px solid var(--border);border-radius:11px;cursor:pointer}.main{color:var(--primary-foreground);background:var(--primary);border-color:var(--primary)}'
            . 'a{color:var(--primary)}a.button{color:var(--foreground)}a.main{color:var(--primary-foreground)}.link{display:inline-block;padding:12px 0}main>:last-child{margin-bottom:0}'
            . 'button:focus-visible,input:focus-visible,a:focus-visible{outline:3px solid var(--primary);outline-offset:3px}';

        $logo = '';
        if (($brand['logo'] ?? null) !== null) {
            $logo = '<picture class="logo">'
                . ($brand['logo_dark'] !== null ? '<source media="(prefers-color-scheme:dark)" srcset="' . self::e($brand['logo_dark']) . '">' : '')
                . '<img src="' . self::e($brand['logo']) . '" alt="' . self::e($brand['name']) . '"></picture>';
        }

        return new Response($status, '<!doctype html><html lang="' . ($language === 'ar' ? 'ar' : 'en') . '" dir="' . ($language === 'ar' ? 'rtl' : 'ltr') . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . self::e($title) . '</title>'
            . '<style>' . $style . '</style></head><body><main>' . $logo . '<h1>' . self::e($title) . '</h1>' . $body . '</main></body></html>', [
                'Content-Type' => 'text/html; charset=utf-8',
                'Cache-Control' => 'no-store',
                'Content-Security-Policy' => SecurityHeaders::SCRIPTLESS_FORM_PAGE,
            ] + $headers);
    }

    public static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Only a picture this server sends itself: the page asks nobody else for anything. */
    private static function ownPath(?string $url): ?string
    {
        return $url !== null && preg_match('#^/(?![/\\\\])#', $url) === 1 ? $url : null;
    }

    /** @return array<string, string> the main colour and the text on it */
    private static function colours(mixed $tokens): array
    {
        $out = [];
        foreach (['primary', 'primary-foreground'] as $name) {
            $value = is_array($tokens) ? ($tokens[$name] ?? null) : null;
            // One colour and nothing that could end the rule it stands in.
            if (is_string($value) && preg_match('/^(#[0-9a-f]{3,8}|(oklch|oklab|lch|lab|rgba?|hsla?)\([0-9a-z.,%\/ -]+\))$/iD', $value) === 1) {
                $out[$name] = $value;
            }
        }

        // One without the other could be unreadable.
        return count($out) === 2 ? $out : [];
    }

    /** @param array<string, string> $tokens */
    private static function css(array $tokens): string
    {
        $css = '';
        foreach ($tokens as $name => $value) {
            $css .= ';--' . $name . ':' . $value;
        }

        return $css;
    }
}
