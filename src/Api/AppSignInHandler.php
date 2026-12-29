<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\CookieManager;
use Whity\Auth\JwtParser;
use Whity\Auth\NativeSignInCodes;
use Whity\Auth\SessionService;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsService;
use Whity\Http\JsonBody;

/**
 * "An app on this device wants to sign in as you" (WHIT-2117): the step between
 * signing in in the browser and an app on the same device getting its one-time
 * code. A provider that remembers the person answers without a screen, so this
 * is where they see that an app is asking, and can say no.
 *
 *   GET  /api/auth/sso/native/confirm → the page, from the cookie the callback set.
 *   POST /api/auth/sso/native/confirm → Continue: the code goes to the app.
 *                                       Cancel: the app hears `access_denied`.
 *                                       Use another account: back to signing in.
 *
 * The person came from a provider, or from the server's own sign-in
 * ({@see AppStartHandler}, WHIT-2175), which has no provider: id 0 and no key.
 *
 * The cookie is not a session. It opens this page only, is good for five
 * minutes and for one answer, and no code exists before Continue. The page is
 * the server's own, so every site has it whatever its front end; it runs no
 * script and can't be framed. The answer is not remembered, and the app is
 * never named: it can't prove which one it is.
 *
 * @phpstan-import-type Brand from AppSignInPage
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
            'other' => 'Use another account',
            'gone' => 'This sign-in is no longer waiting',
            'again' => 'Go back to the app and sign in again.',
        ],
        'ar' => [
            'title' => 'هل تريد تسجيل الدخول إلى التطبيق؟',
            'asks' => 'يريد تطبيق على هذا الجهاز تسجيل الدخول إلى %s بهذا الحساب:',
            'warning' => 'إذا لم تبدأ هذا الآن من تطبيق، فاضغط «إلغاء».',
            'continue' => 'متابعة',
            'cancel' => 'إلغاء',
            'other' => 'استخدام حساب آخر',
            'gone' => 'لم يعد تسجيل الدخول هذا بانتظارك',
            'again' => 'ارجع إلى التطبيق وسجّل الدخول مرة أخرى.',
        ],
    ];

    /** @var \Closure(string, int): void */
    private readonly \Closure $keep;

    /**
     * @param \Closure(int): string $language the language code one person reads
     * @param (\Closure(string, int): void)|null $keep where the cookie goes; tests read it
     * @param (\Closure(Request): Brand)|null $brand how the site this address stands for looks
     */
    public function __construct(
        private readonly PDO $db,
        private readonly JwtParser $jwtParser,
        private readonly NativeSignInCodes $codes,
        private readonly string $appUrl,
        private readonly \Closure $language,
        private readonly ?AuditLoggerInterface $audit = null,
        ?\Closure $keep = null,
        private readonly ?\Closure $brand = null,
        private readonly ?SettingsService $settings = null,
    ) {
        $this->keep = $keep ?? static fn (string $token, int $seconds) => CookieManager::setAppSignInToken($token, $seconds);
    }

    /**
     * The person is signed in: ask them before the app gets anything. What was
     * asked for travels only inside the signed cookie.
     *
     * @param array{port: int, challenge: string, state: string} $target
     * @param int|null $tokenEpoch the epoch they were signed in at; null reads it now
     * @param string|null $language the language they have just signed in in; null uses their own
     * @param int|null $session the browser session that says who they are; when it ends, so does the question
     */
    public function ask(int $profileId, string $email, int $providerId, string $providerKey, int $tenantId, bool $tenantTrust, array $target, ?int $tokenEpoch = null, ?string $language = null, ?int $session = null): Response
    {
        ($this->keep)($this->jwtParser->create([
            'profile_id' => $profileId,
            'email' => $email,
            'provider_id' => $providerId,
            'provider_key' => $providerKey,
            'tenant_id' => $tenantId,
            'tenant_trust' => $tenantTrust,
            // A password change or "sign out everywhere" meanwhile ends the question too.
            'token_epoch' => $tokenEpoch ?? $this->epochOf($profileId),
            'language' => $language ?? '',
            'session' => $session ?? 0,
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
        if ($asked === null || $this->isSpent($asked['jti']) || !$this->stands($asked)) {
            return $this->gone($asked['profile_id'] ?? null);
        }
        $words = $this->words($asked['profile_id'], $language, $asked['language']);

        return AppSignInPage::render($language, $words['title'],
            '<p>' . sprintf(self::e($words['asks']), '<strong><bdi>' . self::e($this->place($asked['tenant_id'])) . '</bdi></strong>') . '</p>'
            . '<div class="who"><bdi>' . self::e($this->nameOf($asked['profile_id'])) . '</bdi><span><bdi>' . self::e($asked['email']) . '</bdi></span></div>'
            . '<p>' . self::e($words['warning']) . '</p>'
            . '<form method="post" action="' . self::PAGE . '"><input type="hidden" name="check" value="' . self::e($asked['check']) . '">'
            . '<button class="main" name="answer" value="continue">' . self::e($words['continue']) . '</button>'
            . '<button name="answer" value="cancel">' . self::e($words['cancel']) . '</button>'
            // Only where this server's own sign-in asked: a provider picks its accounts itself.
            . ($asked['provider_id'] === 0 ? '<button name="answer" value="other">' . self::e($words['other']) . '</button>' : '') . '</form>',
            200,
            $this->brand === null ? null : ($this->brand)($request),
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
        if (!$this->spend($asked['jti'], $asked['exp']) || !$this->stands($asked)) {
            return $this->gone($asked['profile_id']);
        }
        if (($form['answer'] ?? null) === 'other' && $asked['provider_id'] === 0) {
            return new Response(303, '', ['Cache-Control' => 'no-store', 'Location' => AppStartHandler::START . '?' . http_build_query([
                'port' => $asked['port'], 'code_challenge' => $asked['challenge'], 'state' => $asked['state'], 'again' => '1',
            ] + ($asked['language'] === '' ? [] : ['lang' => $asked['language']]))]);
        }
        // Anything but Continue is a no.
        $yes = ($form['answer'] ?? null) === 'continue';
        $this->audit?->record($yes ? 'auth.native.code_issued' : 'auth.native.cancelled', [
            'tenant_id' => null,
            'actor_id' => $asked['profile_id'],
            'target_type' => 'profile',
            'target_id' => $asked['profile_id'],
            'metadata' => ($asked['provider_id'] === 0 ? [] : ['provider_key' => $asked['provider_key']]) + ['port' => $asked['port']],
        ]);

        return SsoAuthHandler::loopbackRedirect($asked['port'], $asked['state'], $yes ? ['code' => $this->codes->issue(
            $asked['profile_id'],
            $asked['email'],
            $asked['provider_id'],
            $asked['tenant_id'],
            $asked['tenant_trust'],
            $asked['challenge'],
            $asked['token_epoch'],
        )] : ['error' => 'access_denied']);
    }

    /**
     * What waits for an answer, from the signed cookie; null when nothing does.
     *
     * @return array{jti: string, exp: int, profile_id: int, email: string, provider_id: int, provider_key: string, tenant_id: int, tenant_trust: bool, token_epoch: int, port: int, challenge: string, state: string, check: string, language: string, session: int}|null
     */
    private function asked(): ?array
    {
        $token = CookieManager::getAppSignInToken();
        $claims = $token === null ? null : $this->jwtParser->parse($token);
        if ($claims === null || ($claims['type'] ?? null) !== self::TOKEN_TYPE) {
            return null;
        }
        foreach (['jti', 'email', 'provider_key', 'challenge', 'state', 'check', 'language'] as $text) {
            if (!is_string($claims[$text] ?? null)) {
                return null;
            }
        }
        foreach (['exp', 'profile_id', 'provider_id', 'tenant_id', 'token_epoch', 'port', 'session'] as $number) {
            if (!is_int($claims[$number] ?? null)) {
                return null;
            }
        }
        if (!is_bool($claims['tenant_trust'] ?? null) || $claims['check'] === '') {
            return null;
        }

        /** @var array{jti: string, exp: int, profile_id: int, email: string, provider_id: int, provider_key: string, tenant_id: int, tenant_trust: bool, token_epoch: int, port: int, challenge: string, state: string, check: string, language: string, session: int} $claims */
        return $claims;
    }

    /**
     * Whether the question may still be answered: apps may sign in here, and
     * nothing has ended the person's sessions, or the one they were known by.
     *
     * @param array{profile_id: int, token_epoch: int, session: int} $asked
     */
    private function stands(array $asked): bool
    {
        return ($this->settings === null || AppStartHandler::allowed($this->settings))
            && $asked['token_epoch'] === $this->epochOf($asked['profile_id'])
            && ($asked['session'] === 0 || (new SessionService($this->db))->isLive($asked['session'], $asked['profile_id']));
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
    private function words(?int $profileId, ?string &$language, string $justRead = ''): array
    {
        $language = isset(self::WORDS[$justRead]) ? $justRead : ($profileId !== null && ($this->language)($profileId) === 'ar' ? 'ar' : 'en');

        return self::WORDS[$language];
    }

    private function gone(?int $profileId): Response
    {
        $words = $this->words($profileId, $language);
        // Nobody known, so no language either: say it in both.
        $other = $profileId !== null ? '' : '<div lang="ar" dir="rtl"><h2>' . self::e(self::WORDS['ar']['gone']) . '</h2><p>' . self::e(self::WORDS['ar']['again']) . '</p></div>';

        return AppSignInPage::render($language, $words['gone'], '<p>' . self::e($words['again']) . '</p>' . $other, 410);
    }

    private static function e(string $text): string
    {
        return AppSignInPage::e($text);
    }
}
