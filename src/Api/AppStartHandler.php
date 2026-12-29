<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\AppSignInRequest;
use Whity\Auth\AuthHandler;
use Whity\Auth\CookieManager;
use Whity\Auth\EmailSignInCodes;
use Whity\Auth\JwtParser;
use Whity\Core\Http\FrontendUrls;
use Whity\Core\Identity\PasswordSignIn;
use Whity\Core\Plugin\PublicForm\BotCheck;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Http\JsonBody;

/**
 * Signing in to an app with this server's own sign-in (WHIT-2175, ADR 0019):
 * no identity provider needed, and nothing for an administrator to turn on.
 *
 *   GET  /api/auth/app/start?port=&code_challenge=&state=
 *        → already signed in in this browser: on to "Sign in to the app?".
 *        → otherwise the sign-in page below.
 *   GET  /api/auth/app/sign-in  → the page, for the step the person is at.
 *   POST /api/auth/app/sign-in  → one step: password, emailed code, second step.
 *
 * Every page is the server's own, so every site has it whatever its front end.
 * They run no script. What was typed goes to the same handlers as any other
 * sign-in ({@see AppSignInRequest}), so their checks, limits, lockouts and
 * audit are the ones that apply here, and nothing here decides a password.
 *
 * A right answer makes no session, not in the browser and not for the app. It
 * leads to {@see AppSignInHandler}, where only the person's Continue gives the
 * app its one-time code. The app then gets what an ordinary sign-in gets.
 *
 * The step the person is at travels in a signed cookie that opens these pages
 * only. Holds no state of its own between requests.
 *
 * @phpstan-import-type Brand from AppSignInPage
 * @phpstan-type Flow array{port: int, challenge: string, state: string, language: string, check: string, until: int, email: string, temp: string, asked: string}
 */
final class AppStartHandler
{
    public const START = '/api/v1/auth/app/start';
    public const PAGE = '/api/v1/auth/app/sign-in';
    public const TOKEN_TYPE = 'app_start';

    /** How long somebody may take to sign in, in seconds, from the app's start to the last step. */
    public const TOKEN_TTL = 600;

    private const WORDS = [
        'en' => [
            'title' => 'Sign in to %s',
            'intro' => 'An app on this device asked you to sign in. You choose whether to let it in on the next page.',
            'email' => 'Email',
            'password' => 'Password',
            'sign_in' => 'Sign in',
            'email_code' => 'Email me a code',
            'with' => 'Continue with %s',
            'code_title' => 'Check your email',
            'code_intro' => 'If %s can be used here, we have sent it a 6-digit code.',
            'code' => '6-digit code',
            'name' => 'Your name',
            'two_title' => 'One more code',
            'two_intro' => 'Enter the code from your authenticator app, or one of your backup codes.',
            'two_code' => 'Code',
            'continue' => 'Continue',
            'over' => 'Start over',
            'other_language' => 'العربية',
            'open' => 'Open %s',
            'resume' => 'I’ve signed in, continue',
            'help' => 'Need help signing in? Open %s',
            'no_match' => 'That email and password don’t match an account here.',
            'wrong_code' => 'That code isn’t right, or it no longer works.',
            'fill' => 'Fill in every box to go on.',
            'bad_email' => 'Enter a valid email address.',
            'bad_name' => 'You’re new here. Enter your name to go on.',
            'wait' => 'Too many tries. Wait a minute, then try again.',
            'paused' => 'Your access is paused. Ask your workspace’s administrator.',
            'pending' => 'Your request to join is waiting for approval. Sign in again once it is approved.',
            'refused' => 'You can’t sign in here right now. Open %s in your browser to see why.',
            'later' => 'We couldn’t do that right now. Try again in a moment.',
            'set_up_title' => 'Set up two-step sign-in first',
            'set_up' => 'Your workspace asks everyone for a second step. Sign in to %s in this browser to set it up, then come back to this page.',
            'browser_first' => 'Sign in to %s in this browser first, then come back to this page.',
            'browser_code' => 'To sign in with an emailed code, sign in to %s in this browser first, then come back to this page.',
            'off_title' => 'Apps can’t sign in here',
            'off' => 'The administrator of %s has turned off signing in from apps. Use it in your browser instead.',
            'bad_title' => 'This link isn’t complete',
            'gone_title' => 'This sign-in is no longer waiting',
            'again' => 'Go back to the app and sign in again.',
        ],
        'ar' => [
            'title' => 'تسجيل الدخول إلى %s',
            'intro' => 'طلب منك تطبيق على هذا الجهاز تسجيل الدخول. تختار في الصفحة التالية هل تسمح له بالدخول.',
            'email' => 'البريد الإلكتروني',
            'password' => 'كلمة المرور',
            'sign_in' => 'تسجيل الدخول',
            'email_code' => 'أرسل إليّ رمزًا بالبريد',
            'with' => 'المتابعة باستخدام %s',
            'code_title' => 'تفقّد بريدك الإلكتروني',
            'code_intro' => 'إذا كان بالإمكان استخدام %s هنا، فقد أرسلنا إليه رمزًا من 6 أرقام.',
            'code' => 'الرمز المكوّن من 6 أرقام',
            'name' => 'اسمك',
            'two_title' => 'رمز واحد بعد',
            'two_intro' => 'أدخل الرمز من تطبيق المصادقة، أو أحد الرموز الاحتياطية التي حفظتها.',
            'two_code' => 'الرمز',
            'continue' => 'متابعة',
            'over' => 'البدء من جديد',
            'other_language' => 'English',
            'open' => 'فتح %s',
            'resume' => 'سجّلت الدخول، متابعة',
            'help' => 'تحتاج إلى مساعدة في تسجيل الدخول؟ افتح %s',
            'no_match' => 'البريد الإلكتروني وكلمة المرور لا يطابقان أي حساب هنا.',
            'wrong_code' => 'هذا الرمز غير صحيح، أو لم يعد صالحًا.',
            'fill' => 'املأ كل الخانات للمتابعة.',
            'bad_email' => 'أدخل عنوان بريد إلكتروني صحيحًا.',
            'bad_name' => 'أنت جديد هنا. أدخل اسمك للمتابعة.',
            'wait' => 'محاولات كثيرة. انتظر دقيقة ثم حاول مرة أخرى.',
            'paused' => 'وصولك موقوف. تواصل مع مسؤول مساحة العمل.',
            'pending' => 'طلب انضمامك بانتظار الموافقة. سجّل الدخول مرة أخرى بعد الموافقة عليه.',
            'refused' => 'لا يمكنك تسجيل الدخول هنا الآن. افتح %s في متصفحك لمعرفة السبب.',
            'later' => 'تعذّر ذلك الآن. حاول مرة أخرى بعد قليل.',
            'set_up_title' => 'أعدّ المصادقة الثنائية أولًا',
            'set_up' => 'تطلب مساحة عملك خطوة ثانية من الجميع. سجّل الدخول إلى %s في هذا المتصفح لإعدادها، ثم ارجع إلى هذه الصفحة.',
            'browser_first' => 'سجّل الدخول إلى %s في هذا المتصفح أولًا، ثم ارجع إلى هذه الصفحة.',
            'browser_code' => 'لتسجيل الدخول برمز يصل إلى بريدك، سجّل الدخول إلى %s في هذا المتصفح أولًا، ثم ارجع إلى هذه الصفحة.',
            'off_title' => 'لا يمكن للتطبيقات تسجيل الدخول هنا',
            'off' => 'أوقف مسؤول %s تسجيل الدخول من التطبيقات. استخدمه من متصفحك بدلًا من ذلك.',
            'bad_title' => 'هذا الرابط غير مكتمل',
            'gone_title' => 'لم يعد تسجيل الدخول هذا بانتظارك',
            'again' => 'ارجع إلى التطبيق وسجّل الدخول مرة أخرى.',
        ],
    ];

    /** @var \Closure(string, int): void */
    private readonly \Closure $keep;

    /**
     * @param \Closure(Request): Response $password the sign-in route's own handler, with its guard
     * @param \Closure(Request): Brand $brand how the site this address stands for looks
     * @param (\Closure(string, int): void)|null $keep where the cookie goes; tests read it
     */
    public function __construct(
        private readonly JwtParser $jwtParser,
        private readonly AuthHandler $auth,
        private readonly \Closure $password,
        private readonly EmailCodeSignInHandler $emailCode,
        private readonly SsoAuthHandler $providers,
        private readonly AppSignInHandler $confirm,
        private readonly SettingsService $settings,
        private readonly BotCheck $bot,
        private readonly FrontendUrls $site,
        private readonly \Closure $brand,
        ?\Closure $keep = null,
    ) {
        $this->keep = $keep ?? static fn (string $token, int $seconds) => CookieManager::setAppStartToken($token, $seconds);
    }

    /**
     * Whether apps may sign people in through this server's pages: on unless
     * the operator turned it off. Also holds back an app's sign-in through a
     * provider ({@see SsoAuthHandler::start()}) and every unused code.
     */
    public static function allowed(SettingsService $settings): bool
    {
        return ($settings->getGlobal()[SettingsRegistry::APP_SIGN_IN] ?? 'true') !== 'false';
    }

    /** @param array<string, string> $params */
    public function start(Request $request, array $params = []): Response
    {
        $brand = ($this->brand)($request);
        $language = self::language($_GET['lang'] ?? null) ?? $brand['language'];
        if (!self::allowed($this->settings)) {
            return $this->off($language, $brand);
        }
        $target = SsoAuthHandler::nativeTarget(self::text($_GET, 'port'), self::text($_GET, 'code_challenge'), self::text($_GET, 'state'));
        if ($target === null) {
            return AppSignInPage::render($language, self::WORDS[$language]['bad_title'], self::p(self::WORDS[$language]['again']), 400, $brand);
        }

        // Somebody who is signed in here is only asked whether the app may be
        // too. `again`: they chose another account on that page.
        $here = ($_GET['again'] ?? null) === '1' ? null : $this->auth->signedInHere();
        if ($here !== null) {
            // A session that one workspace's own provider gave stays inside that workspace.
            return $this->confirm->ask($here['profile_id'], $here['email'], 0, '', $here['confined_to'] ?? 0, $here['confined_to'] !== null, $target, $here['token_epoch'], null, $here['session']);
        }

        return $this->goOn($target + [
            'language' => $language, 'check' => '', 'until' => time() + self::TOKEN_TTL, 'email' => '', 'temp' => '', 'asked' => '',
        ]);
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $brand = ($this->brand)($request);
        $flow = $this->flow();
        $language = self::language($_GET['lang'] ?? null) ?? $flow['language'] ?? $brand['language'];
        if (!self::allowed($this->settings)) {
            return $this->off($language, $brand);
        }
        if ($flow === null) {
            return $this->gone($language, $brand);
        }
        if ($language !== $flow['language']) {
            $flow = $this->keepFlow(['language' => $language] + $flow);
        }

        return $this->page($request, $flow, $brand);
    }

    /** @param array<string, string> $params */
    public function answer(Request $request, array $params = []): Response
    {
        $brand = ($this->brand)($request);
        $flow = $this->flow();
        $language = $flow['language'] ?? $brand['language'];
        if (!self::allowed($this->settings)) {
            return $this->off($language, $brand);
        }
        $form = JsonBody::parsed($request);
        // An answer has to come from the page: only it and the cookie hold this value.
        if ($flow === null || !hash_equals($flow['check'], self::text($form, 'check') ?? '')) {
            return $this->gone($language, $brand);
        }

        // Kept in the cookie to fill the box again, so no longer than an address may be.
        $email = mb_substr(self::line($form, 'email'), 0, 255);
        $code = self::line($form, 'code');
        switch (self::text($form, 'step')) {
            case 'password':
                $password = self::text($form, 'password') ?? '';
                if ($email === '' || $password === '') {
                    return $this->page($request, ['email' => $email] + $flow, $brand, 'fill', 422);
                }
                $ask = AppSignInRequest::of($request, '/api/v1/login', ['email' => $email, 'password' => $password]);

                return $this->after(($this->password)($ask), $ask, $request, ['email' => $email] + $flow, $brand);

            case 'email_code':
                if (!$this->emailsCodes()) {
                    return $this->page($request, $flow, $brand);
                }
                $ask = AppSignInRequest::of($request, '/api/v1/auth/email-code', ['email' => $email, 'language' => $language]);

                return $this->after($this->emailCode->request($ask), $ask, $request, ['email' => $email] + $flow, $brand);

            case 'code':
                if ($flow['asked'] === '') {
                    return $this->page($request, $flow, $brand);
                }
                $ask = AppSignInRequest::of($request, '/api/v1/auth/email-code/verify', [
                    'challenge' => $flow['asked'], 'code' => $code, 'name' => self::line($form, 'name'),
                ]);

                return $this->after($this->emailCode->verify($ask), $ask, $request, $flow, $brand);

            case 'two_step':
                if ($flow['temp'] === '') {
                    return $this->page($request, $flow, $brand);
                }
                $ask = AppSignInRequest::of($request, '/api/v1/login/2fa', ['temp_token' => $flow['temp'], 'code' => $code]);

                return $this->after($this->auth->handle2fa($ask), $ask, $request, $flow, $brand);

            default:
                return $this->goOn(['temp' => '', 'asked' => ''] + $flow);
        }
    }

    /**
     * What the ordinary sign-in said, as the next page.
     *
     * @param Flow $flow
     * @param Brand $brand
     */
    private function after(Response $said, AppSignInRequest $ask, Request $request, array $flow, array $brand): Response
    {
        $proof = $ask->proof();
        if ($proof !== null) {
            CookieManager::clearAppStartToken();

            return $this->confirm->ask(
                $proof['profile_id'],
                $proof['email'],
                0,
                '',
                0,
                false,
                ['port' => $flow['port'], 'challenge' => $flow['challenge'], 'state' => $flow['state']],
                $proof['token_epoch'],
                $flow['language'],
            );
        }

        $status = $said->getStatusCode();
        $answer = JsonBody::decode($said->getBody());
        $data = is_array($answer['data'] ?? null) ? $answer['data'] : [];
        // How a refusal carries its details differs by endpoint; the words it uses are looked for in both places.
        $why = is_array($answer['details'] ?? null) ? $answer['details'] + $answer : $answer;

        if (is_string($answer['temp_token'] ?? null)) {
            return $this->goOn(['temp' => $answer['temp_token'], 'asked' => ''] + $flow);
        }
        if (is_string($data['challenge'] ?? null)) {
            return $this->goOn(['asked' => $data['challenge'], 'temp' => ''] + $flow);
        }
        if (($answer['requires_2fa_enrollment'] ?? false) === true) {
            return $this->inBrowserFirst($flow, $brand, 'set_up_title', 'set_up');
        }
        if (($data['status'] ?? null) === 'pending_approval') {
            return $this->page($request, ['asked' => ''] + $flow, $brand, 'pending', 403);
        }
        if ($status === 429) {
            $wait = $said->getHeaders()['retry-after'] ?? $said->getHeaders()['Retry-After'] ?? '60';

            return $this->page($request, $flow, $brand, 'wait', 429, ['Retry-After' => (string) $wait]);
        }
        if (($why['reason'] ?? null) === 'access_paused') {
            return $this->page($request, $flow, $brand, 'paused', 403);
        }
        if ($status === 422) {
            return $this->page($request, $flow, $brand, $flow['asked'] !== '' ? 'bad_name' : 'bad_email', 422);
        }
        if ($status === 401) {
            return $this->page($request, $flow, $brand, $flow['temp'] !== '' || $flow['asked'] !== '' ? 'wrong_code' : 'no_match', 401);
        }

        return $status >= 500
            ? $this->page($request, $flow, $brand, 'later', 503)
            : $this->page($request, $flow, $brand, 'refused', 403);
    }

    /**
     * The page for the step the person is at.
     *
     * @param Flow $flow
     * @param Brand $brand
     * @param array<string, string> $headers
     */
    private function page(Request $request, array $flow, array $brand, ?string $problem = null, int $status = 200, array $headers = []): Response
    {
        $words = self::WORDS[$flow['language']];
        $site = $brand['name'];
        $said = $problem === null ? '' : '<p class="problem" role="alert">' . self::with($words[$problem], $site) . '</p>';
        $form = '<form method="post" action="' . self::PAGE . '"><input type="hidden" name="check" value="' . AppSignInPage::e($flow['check']) . '">';
        $over = '<form method="post" action="' . self::PAGE . '"><input type="hidden" name="check" value="' . AppSignInPage::e($flow['check']) . '">'
            . '<button name="step" value="over">' . AppSignInPage::e($words['over']) . '</button></form>';

        if ($flow['temp'] !== '') {
            return AppSignInPage::render($flow['language'], $words['two_title'], $said . self::p($words['two_intro']) . $form
                . self::box($words['two_code'], 'code', 'text', 'autocomplete="one-time-code" autocapitalize="off" spellcheck="false" dir="ltr" required autofocus')
                . self::main('two_step', $words['continue']) . '</form>' . $over . $this->foot($flow, $site), $status, $brand, $headers);
        }
        if ($flow['asked'] !== '') {
            $name = $problem === 'bad_name' ? self::box($words['name'], 'name', 'text', 'autocomplete="name" maxlength="120" required') : '';

            return AppSignInPage::render($flow['language'], $words['code_title'], $said . '<p>' . self::with($words['code_intro'], $flow['email']) . '</p>' . $form
                . self::box($words['code'], 'code', 'text', 'inputmode="numeric" autocomplete="one-time-code" dir="ltr" required autofocus') . $name
                . self::main('code', $words['continue']) . '</form>' . $over . $this->foot($flow, $site), $status, $brand, $headers);
        }

        $passwords = PasswordSignIn::allowed($this->settings);
        $codes = $this->emailsCodes();
        $ways = '';
        foreach ($this->providers->signInProviders($request) as $provider) {
            $name = $provider['display_names'][$flow['language']] ?? $provider['display_name'];
            $ways .= '<a class="button' . ($ways === '' && !$passwords && !$codes ? ' main' : '') . '" href="'
                . AppSignInPage::e('/api/v1/auth/sso/' . rawurlencode($provider['provider_key']) . '/start?mode=native&' . self::query($flow)) . '"><span>'
                . self::with($words['with'], $name) . '</span></a>';
        }
        if (!$passwords && !$codes && $ways === '') {
            return $this->inBrowserFirst($flow, $brand, 'title', 'browser_first', $said, $status);
        }

        $body = $said . self::p($words['intro']);
        if ($passwords || $codes) {
            $body .= $form . self::box($words['email'], 'email', 'email', 'autocomplete="username" autocapitalize="off" spellcheck="false" dir="ltr" maxlength="255" required value="' . AppSignInPage::e($flow['email']) . '"')
                . ($passwords ? self::box($words['password'], 'password', 'password', 'autocomplete="current-password" dir="ltr" required') . self::main('password', $words['sign_in']) : '')
                . ($codes ? ($passwords
                    // The same form, without the password it doesn't need.
                    ? '<button name="step" value="email_code" formnovalidate>' . AppSignInPage::e($words['email_code']) . '</button>'
                    : self::main('email_code', $words['email_code'])) : '')
                . '</form>';
        }
        if ($ways !== '') {
            $body .= '<div class="ways">' . $ways . '</div>';
        }
        // The check that a person is asking needs a script, which this page doesn't run.
        if (!$codes && EmailSignInCodes::allowed($this->settings)) {
            $body .= '<p class="note">' . self::with($words['browser_code'], $site) . '</p>' . $this->inBrowser($flow, $site);
        }

        return AppSignInPage::render($flow['language'], sprintf($words['title'], $site), $body . $this->foot($flow, $site), $status, $brand, $headers);
    }

    /**
     * Something only the site itself can do: there, in this browser, and back.
     *
     * @param Flow $flow
     * @param Brand $brand
     */
    private function inBrowserFirst(array $flow, array $brand, string $title, string $words, string $said = '', int $status = 200): Response
    {
        $all = self::WORDS[$flow['language']];

        return AppSignInPage::render($flow['language'], sprintf($all[$title], $brand['name']),
            $said . '<p>' . self::with($all[$words], $brand['name']) . '</p>' . $this->inBrowser($flow, $brand['name'], true), $status, $brand);
    }

    /** @param Flow $flow */
    private function inBrowser(array $flow, string $site, bool $main = false): string
    {
        $words = self::WORDS[$flow['language']];

        return '<div class="ways"><a class="button' . ($main ? ' main' : '') . '" target="_blank" rel="noopener" href="' . AppSignInPage::e($this->site->linkOrPath(FrontendUrls::SSO_LOGIN)) . '"><span>'
            . self::with($words['open'], $site) . '</span></a>'
            . '<a class="button" href="' . AppSignInPage::e(self::START . '?' . self::query($flow) . '&lang=' . $flow['language']) . '">' . AppSignInPage::e($words['resume']) . '</a></div>';
    }

    /** @param Flow $flow */
    private function foot(array $flow, string $site): string
    {
        $words = self::WORDS[$flow['language']];
        $other = $flow['language'] === 'ar' ? 'en' : 'ar';

        return '<div><a class="link" target="_blank" rel="noopener" href="' . AppSignInPage::e($this->site->linkOrPath(FrontendUrls::SSO_LOGIN)) . '">' . self::with($words['help'], $site) . '</a><br>'
            . '<a class="link" lang="' . $other . '" href="' . self::PAGE . '?lang=' . $other . '">' . AppSignInPage::e($words['other_language']) . '</a></div>';
    }

    /** @param Brand $brand */
    private function off(string $language, array $brand): Response
    {
        $words = self::WORDS[$language];

        return AppSignInPage::render($language, $words['off_title'], '<p>' . self::with($words['off'], $brand['name']) . '</p>', 403, $brand);
    }

    /** @param Brand $brand */
    private function gone(string $language, array $brand): Response
    {
        $words = self::WORDS[$language];

        return AppSignInPage::render($language, $words['gone_title'], self::p($words['again']), 410, $brand);
    }

    /** Whether this page can send a code: they are on, and need no check that a person is asking. */
    private function emailsCodes(): bool
    {
        return EmailSignInCodes::allowed($this->settings) && !$this->bot->isRequired() && $this->bot->allowsNoBotCheck();
    }

    /** @param Flow $flow */
    private function goOn(array $flow): Response
    {
        $this->keepFlow($flow);

        // 303: what follows an answer from a form is always a plain GET.
        return new Response(303, '', ['Location' => self::PAGE, 'Cache-Control' => 'no-store']);
    }

    /**
     * @param Flow $flow
     * @return Flow
     */
    private function keepFlow(array $flow): array
    {
        // A new value for every step, so an older page's form is worth nothing.
        $flow['check'] = bin2hex(random_bytes(16));
        $seconds = max(1, $flow['until'] - time());
        ($this->keep)($this->jwtParser->create($flow, $seconds, self::TOKEN_TYPE), $seconds);

        return $flow;
    }

    /** @return Flow|null what the signed cookie says; null when no app is waiting */
    private function flow(): ?array
    {
        $token = CookieManager::getAppStartToken();
        $claims = $token === null ? null : $this->jwtParser->parse($token);
        if ($claims === null || ($claims['type'] ?? null) !== self::TOKEN_TYPE) {
            return null;
        }
        $flow = [];
        foreach (['challenge', 'state', 'language', 'check', 'email', 'temp', 'asked'] as $text) {
            if (!is_string($claims[$text] ?? null)) {
                return null;
            }
            $flow[$text] = $claims[$text];
        }
        foreach (['port', 'until'] as $number) {
            if (!is_int($claims[$number] ?? null)) {
                return null;
            }
            $flow[$number] = $claims[$number];
        }
        if ($flow['check'] === '' || !isset(self::WORDS[$flow['language']])) {
            return null;
        }
        // The second step waits less long than this page: back to the first one.
        if ($flow['temp'] !== '' && $this->jwtParser->parse($flow['temp']) === null) {
            $flow['temp'] = '';
        }

        /** @var Flow $flow */
        return $flow;
    }

    /** @param Flow $flow */
    private static function query(array $flow): string
    {
        return http_build_query(['port' => $flow['port'], 'code_challenge' => $flow['challenge'], 'state' => $flow['state']]);
    }

    private static function language(mixed $code): ?string
    {
        return is_string($code) && isset(self::WORDS[$code]) ? $code : null;
    }

    /** @param array<array-key, mixed> $from */
    private static function text(array $from, string $name): ?string
    {
        return is_string($from[$name] ?? null) ? $from[$name] : null;
    }

    /** @param array<array-key, mixed> $from */
    private static function line(array $from, string $name): string
    {
        return trim(mb_scrub(self::text($from, $name) ?? '', 'UTF-8'));
    }

    private static function p(string $words): string
    {
        return '<p>' . AppSignInPage::e($words) . '</p>';
    }

    /** Words with a name in them, which may be in the other direction. */
    private static function with(string $words, string $name): string
    {
        return str_replace('%s', '<bdi>' . AppSignInPage::e($name) . '</bdi>', AppSignInPage::e($words));
    }

    private static function box(string $label, string $name, string $type, string $more): string
    {
        return '<label>' . AppSignInPage::e($label) . '<input name="' . $name . '" type="' . $type . '" ' . $more . '></label>';
    }

    private static function main(string $step, string $words): string
    {
        return '<button class="main" name="step" value="' . $step . '">' . AppSignInPage::e($words) . '</button>';
    }
}
