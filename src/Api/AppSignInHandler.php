<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\CookieManager;
use Whity\Auth\JwtParser;
use Whity\Auth\NativeSignInCodes;
use Whity\Auth\SignedOutBefore;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Http\JsonBody;
use Whity\Http\SecurityHeaders;

/**
 * "An app on this device wants to sign in as you" (WHIT-2117): the step between
 * signing in in the browser and an app on the same device getting its one-time
 * code. A provider that remembers the person answers without a screen, so this
 * is where they see that an app is asking, and can say no.
 *
 *   GET  /api/auth/sso/native/confirm → the page, from the cookie the callback set.
 *   POST /api/auth/sso/native/confirm → Continue: the code goes to the app.
 *                                       Cancel: the app hears `access_denied`.
 *
 * The cookie is not a session. It opens this page only, is good for five
 * minutes and for one answer, and no code exists before Continue. The page is
 * the server's own, so every site has it whatever its front end; it runs no
 * script and can't be framed. The answer is not remembered, and the app is
 * never named: it can't prove which one it is.
 */
final class AppSignInHandler
{
    public const TOKEN_TYPE = 'app_sign_in';

    /** As long as the apps wait for an answer, in seconds. */
    public const TOKEN_TTL = 300;

    /** Under the API's own version prefix, where the callback is too. */
    public const PAGE = '/api/v1/auth/sso/native/confirm';

    private const WORDS = [
        'en' => [
            'title' => 'Sign in to the app?',
            'asks' => 'An app on this device wants to sign in to %s as:',
            'warning' => 'If you didn’t just start this in an app, press Cancel.',
            'continue' => 'Continue',
            'cancel' => 'Cancel',
            'gone' => 'This sign-in is no longer waiting',
            'again' => 'Go back to the app and sign in again.',
        ],
        'ar' => [
            'title' => 'هل تريد تسجيل الدخول إلى التطبيق؟',
            'asks' => 'يريد تطبيق على هذا الجهاز تسجيل الدخول إلى %s بهذا الحساب:',
            'warning' => 'إذا لم تبدأ هذا الآن من تطبيق، فاضغط «إلغاء».',
            'continue' => 'متابعة',
            'cancel' => 'إلغاء',
            'gone' => 'لم يعد تسجيل الدخول هذا بانتظارك',
            'again' => 'ارجع إلى التطبيق وسجّل الدخول مرة أخرى.',
        ],
    ];

    /** @var \Closure(string, int): void */
    private readonly \Closure $keep;

    /**
     * @param \Closure(int): string $language the language code one person reads
     * @param (\Closure(string, int): void)|null $keep where the cookie goes; tests read it
     */
    public function __construct(
        private readonly PDO $db,
        private readonly JwtParser $jwtParser,
        private readonly NativeSignInCodes $codes,
        private readonly string $appUrl,
        private readonly \Closure $language,
        private readonly ?AuditLoggerInterface $audit = null,
        ?\Closure $keep = null,
    ) {
        $this->keep = $keep ?? static fn (string $token, int $seconds) => CookieManager::setAppSignInToken($token, $seconds);
    }

    /**
     * The person is signed in by the provider: ask them before the app gets
     * anything. What was asked for travels only inside the signed cookie.
     *
     * @param array{port: int, challenge: string, state: string} $target
     */
    public function ask(int $profileId, string $email, int $providerId, string $providerKey, int $tenantId, bool $tenantTrust, array $target): Response
    {
        ($this->keep)($this->jwtParser->create([
            'profile_id' => $profileId,
            'email' => $email,
            'provider_id' => $providerId,
            'provider_key' => $providerKey,
            'tenant_id' => $tenantId,
            'tenant_trust' => $tenantTrust,
            // A password change or "sign out everywhere" meanwhile ends the question too.
            'token_epoch' => $this->epochOf($profileId),
            'port' => $target['port'],
            'challenge' => $target['challenge'],
            'state' => $target['state'],
            // Also in the page's form: an answer has to come from the page.
            'check' => bin2hex(random_bytes(16)),
        ], self::TOKEN_TTL, self::TOKEN_TYPE), self::TOKEN_TTL);

        return new Response(303, '', ['Location' => self::PAGE, 'Cache-Control' => 'no-store']);
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $asked = $this->asked();
        if ($asked === null || $this->isSpent($asked['jti']) || $this->isSignedOutSince($asked)) {
            return $this->gone($asked['profile_id'] ?? null);
        }
        $words = $this->words($asked['profile_id'], $language);

        return $this->page($language, $words['title'],
            '<p>' . sprintf(self::e($words['asks']), '<strong><bdi>' . self::e($this->place($asked['tenant_id'])) . '</bdi></strong>') . '</p>'
            . '<div class="who"><bdi>' . self::e($this->nameOf($asked['profile_id'])) . '</bdi><span><bdi>' . self::e($asked['email']) . '</bdi></span></div>'
            . '<p>' . self::e($words['warning']) . '</p>'
            . '<form method="post" action="' . self::PAGE . '"><input type="hidden" name="check" value="' . self::e($asked['check']) . '">'
            . '<button class="main" name="answer" value="continue">' . self::e($words['continue']) . '</button>'
            . '<button name="answer" value="cancel">' . self::e($words['cancel']) . '</button></form>'
        );
    }

    /** @param array<string, string> $params */
    public function answer(Request $request, array $params = []): Response
    {
        $asked = $this->asked();
        $form = JsonBody::parsed($request);
        $check = is_string($form['check'] ?? null) ? $form['check'] : '';
        if ($asked === null || !hash_equals($asked['check'], $check)) {
            return $this->gone($asked['profile_id'] ?? null);
        }
        CookieManager::clearAppSignInToken();
        if (!$this->spend($asked['jti'], $asked['exp']) || $this->isSignedOutSince($asked)) {
            return $this->gone($asked['profile_id']);
        }
        // Anything but Continue is a no.
        $yes = ($form['answer'] ?? null) === 'continue';
        $this->audit?->record($yes ? 'auth.native.code_issued' : 'auth.native.cancelled', [
            'tenant_id' => null,
            'actor_id' => $asked['profile_id'],
            'target_type' => 'profile',
            'target_id' => $asked['profile_id'],
            'metadata' => ['provider_key' => $asked['provider_key'], 'port' => $asked['port']],
        ]);

        return SsoAuthHandler::loopbackRedirect($asked['port'], $asked['state'], $yes ? ['code' => $this->codes->issue(
            $asked['profile_id'],
            $asked['email'],
            $asked['provider_id'],
            $asked['tenant_id'],
            $asked['tenant_trust'],
            $asked['challenge'],
            $asked['token_epoch'],
            askedAt: $asked['iat'],
        )] : ['error' => 'access_denied']);
    }

    /**
     * What waits for an answer, from the signed cookie; null when nothing does.
     *
     * @return array{jti: string, iat: int, exp: int, profile_id: int, email: string, provider_id: int, provider_key: string, tenant_id: int, tenant_trust: bool, token_epoch: int, port: int, challenge: string, state: string, check: string}|null
     */
    private function asked(): ?array
    {
        $token = CookieManager::getAppSignInToken();
        $claims = $token === null ? null : $this->jwtParser->parse($token);
        if ($claims === null || ($claims['type'] ?? null) !== self::TOKEN_TYPE) {
            return null;
        }
        foreach (['jti', 'email', 'provider_key', 'challenge', 'state', 'check'] as $text) {
            if (!is_string($claims[$text] ?? null)) {
                return null;
            }
        }
        foreach (['iat', 'exp', 'profile_id', 'provider_id', 'tenant_id', 'token_epoch', 'port'] as $number) {
            if (!is_int($claims[$number] ?? null)) {
                return null;
            }
        }
        if (!is_bool($claims['tenant_trust'] ?? null) || $claims['check'] === '') {
            return null;
        }

        /** @var array{jti: string, iat: int, exp: int, profile_id: int, email: string, provider_id: int, provider_key: string, tenant_id: int, tenant_trust: bool, token_epoch: int, port: int, challenge: string, state: string, check: string} $claims */
        return $claims;
    }

    /** One answer per question, also when two arrive at once. */
    private function spend(string $jti, int $expires): bool
    {
        $stmt = $this->db->prepare('INSERT INTO revoked_tokens (jti, expires_at) VALUES (?, ?) ON CONFLICT (jti) DO NOTHING');
        $stmt->execute([$jti, date('Y-m-d H:i:s', $expires)]);

        return $stmt->rowCount() === 1;
    }

    private function isSpent(string $jti): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM revoked_tokens WHERE jti = ?');
        $stmt->execute([$jti]);

        return $stmt->fetchColumn() !== false;
    }

    /** The workspace whose own sign-in this is, or the address of the site. */
    private function place(int $tenantId): string
    {
        if ($tenantId > 0) {
            $stmt = $this->db->prepare('SELECT name FROM tenants WHERE id = ?');
            $stmt->execute([$tenantId]);
            $name = trim((string) $stmt->fetchColumn());
            if ($name !== '') {
                return $name;
            }
        }

        return (string) (parse_url($this->appUrl, PHP_URL_HOST) ?: 'Whity');
    }

    /**
     * Whether something ended the person's sessions since they were asked: a new
     * epoch, or the moment Whity ID named (WHIT-2128).
     *
     * @param array{profile_id: int, token_epoch: int, iat: int} $asked
     */
    private function isSignedOutSince(array $asked): bool
    {
        return $asked['token_epoch'] !== $this->epochOf($asked['profile_id'])
            || SignedOutBefore::refuses($this->db, $asked['profile_id'], $asked['iat']);
    }

    private function epochOf(int $profileId): int
    {
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $stmt = $this->db->prepare('SELECT token_epoch FROM profiles WHERE id = ?');
        $stmt->execute([$profileId]);
        $epoch = $stmt->fetchColumn();

        return $epoch === false ? -1 : (int) $epoch;
    }

    private function nameOf(int $profileId): string
    {
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $stmt = $this->db->prepare('SELECT display_name FROM profiles WHERE id = ?');
        $stmt->execute([$profileId]);

        return trim((string) $stmt->fetchColumn());
    }

    /**
     * @param-out 'ar'|'en' $language
     * @return array<string, string>
     */
    private function words(?int $profileId, ?string &$language): array
    {
        $language = $profileId !== null && ($this->language)($profileId) === 'ar' ? 'ar' : 'en';

        return self::WORDS[$language];
    }

    private function gone(?int $profileId): Response
    {
        $words = $this->words($profileId, $language);
        // Nobody known, so no language either: say it in both.
        $other = $profileId !== null ? '' : '<div lang="ar" dir="rtl"><h2>' . self::e(self::WORDS['ar']['gone']) . '</h2><p>' . self::e(self::WORDS['ar']['again']) . '</p></div>';

        return $this->page($language, $words['gone'], '<p>' . self::e($words['again']) . '</p>' . $other, 410);
    }

    private function page(string $language, string $title, string $body, int $status = 200): Response
    {
        // The web app's tokens (docs/design/handoff/web/tokens.css), written out: this page loads nothing.
        $style = ':root{color-scheme:light dark;--background:oklch(0.95 0 0);--foreground:oklch(0.145 0 0);--card:oklch(1 0 0);--primary:oklch(0.5 0.16 255);'
            . '--primary-foreground:#ffffff;--muted-foreground:oklch(0.52 0 0);--border:oklch(0.922 0 0)}'
            . '@media (prefers-color-scheme:dark){:root{--background:oklch(0.145 0 0);--foreground:oklch(0.985 0 0);--card:oklch(0.205 0 0);--primary:oklch(0.7 0.15 255);'
            . '--primary-foreground:oklch(0.205 0 0);--muted-foreground:oklch(0.708 0 0);--border:oklch(1 0 0 / 0.1)}}'
            . '*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:16px;background:var(--background);color:var(--foreground);'
            . 'font:400 17px/1.6 "Noto Sans","Noto Sans Arabic",system-ui,sans-serif}'
            . 'main{width:100%;max-width:420px;padding:24px;background:var(--card);border:1px solid var(--border);border-radius:16px;overflow-wrap:anywhere}'
            . 'h1,h2{margin:0 0 12px;font-size:22px;line-height:1.3;font-weight:600}p{margin:0 0 16px}strong{font-weight:600}.who span{color:var(--muted-foreground)}'
            . '.who{margin:0 0 16px;padding:12px 16px;border:1px solid var(--border);border-radius:12px;font-weight:600}.who span{display:block;font-size:15px;font-weight:400}'
            . 'form{display:grid;gap:12px}button{min-height:52px;padding:0 16px;font:inherit;font-weight:600;color:var(--foreground);background:transparent;'
            . 'border:1px solid var(--border);border-radius:11px;cursor:pointer}button.main{color:var(--primary-foreground);background:var(--primary);border-color:var(--primary)}'
            . 'button:focus-visible{outline:3px solid var(--primary);outline-offset:3px}';

        return new Response($status, '<!doctype html><html lang="' . $language . '" dir="' . ($language === 'ar' ? 'rtl' : 'ltr') . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . self::e($title) . '</title>'
            . '<style>' . $style . '</style></head><body><main><h1>' . self::e($title) . '</h1>' . $body . '</main></body></html>', [
                'Content-Type' => 'text/html; charset=utf-8',
                'Cache-Control' => 'no-store',
                'Content-Security-Policy' => SecurityHeaders::SCRIPTLESS_FORM_PAGE,
            ]);
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
