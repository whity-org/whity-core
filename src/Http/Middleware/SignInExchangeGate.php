<?php

declare(strict_types=1);

namespace Whity\Http\Middleware;

use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Plugin\PluginPublicRoutes;
use Whity\Core\Plugin\PublicForm\PublicFormOrigins;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Router;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Http\Cors;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;

/**
 * Everything the host does before and after a plugin's sign-in exchange
 * (SDK 1.255, WHIT-1810): the route a native app calls to swap a one-time code
 * for a token, before it has any session. A plugin declares it with
 * `'public' => 'token'` on POST `/api/<slug>/auth/<name>`.
 *
 * WHY THE HOST DOES IT. As with {@see PublicFormGate}: a check a plugin has to
 * remember is a check some plugin forgets. The tenant middleware and the handler
 * wrapper both refuse a request this gate didn't pass, so the route can't be
 * reached any other way.
 *
 * BEFORE THE HANDLER, in this order:
 *
 *  1. Cookies, Authorization and the tenant header are removed. Nobody is signed
 *     in and no workspace is set: the handler decides from its code alone.
 *  2. The route's own `rateLimit`, a minute, per address. Counted here and not
 *     by the general limiter, so `RATE_LIMIT_ENABLED=0` doesn't switch it off.
 *  3. Nothing in the address after `?`, because addresses are written to logs.
 *  4. Body cap, and JSON only: another site's page can't send JSON without a
 *     preflight, which the CORS allowlist refuses.
 *  5. Origin, when the caller sends one: this site's own or an allowed one. A
 *     native app sends none.
 *  6. Whether this plugin may offer a sign-in here, see
 *     {@see \Whity\Core\Plugin\Trust\SignInExchangeTrust}. Asked on every call,
 *     so a withdrawn mark closes the route at once.
 *
 * AFTER IT: the answer is `no-store`, sets no cookie, and a 5xx loses its text
 * and its logged cause, since both are kept in the operator's error list and
 * could carry a code or a token.
 *
 * WHAT IT CAN'T DO is make the code safe. The code being unguessable, used once,
 * short-lived and bound to the app that asked (PKCE) is the plugin's work, in
 * docs/wiki/Plugin-Sign-In-Exchange.md.
 *
 * Runs after the pre-auth limiter and before anything that reads a credential.
 * Holds no request state, so it is safe in a FrankenPHP worker.
 */
final class SignInExchangeGate
{
    /** A code, a verifier and a few names. An identity provider's own token fits too. */
    public const MAX_BODY_BYTES = 16384;

    /**
     * @param \Closure(string, string): bool $mayOfferSignIn Asked with the plugin's name and the name it is installed under.
     * @param (\Closure(): list<string>)|null $instanceOrigins
     */
    public function __construct(
        private readonly Router $router,
        private readonly SharedStoreInterface $store,
        private readonly \Closure $mayOfferSignIn,
        private readonly ?\Closure $instanceOrigins = null,
    ) {
    }

    public function handle(Request $request, callable $next): Response
    {
        $route = PluginPublicRoutes::tokenFor($request, $this->router);
        if ($route === null) {
            return $next($request);
        }

        $response = $this->exchange($request, $route, $next);
        if ($response->getStatusCode() >= 500) {
            ScrubbedErrorLog::takeLastFailure();
            $response = Response::error('Sign-in could not be finished. Please try again.', $response->getStatusCode());
        }
        if (!headers_sent()) {
            header_remove('Set-Cookie');
        }

        return self::uncached($response);
    }

    /** @param array{owner: string, installed: string, name: string, path: string, limit: int} $route */
    private function exchange(Request $request, array $route, callable $next): Response
    {
        $host = strtolower(trim((string) $request->getHeader('Host')));
        $hasQuery = $_GET !== [] || str_contains($request->getPath(), '?');
        $request = PublicFormGate::anonymous($request);

        try {
            $rule = RateLimits::pluginSignInPerAddress($route['limit']);
            $limited = $rule->hit($this->store, 'pluginsignin:ip:' . hash('sha256', $route['path']) . ':' . (ClientIp::countingKey(ClientIp::fromRequest($request)) ?? 'unknown'));
            if ($limited !== null) {
                return $limited;
            }

            if ($hasQuery) {
                return Response::error('Send the sign-in code in the body, never in the address', 400);
            }

            $declared = $request->getHeader('Content-Length');
            if (strlen($request->getBody()) > self::MAX_BODY_BYTES || ($declared !== null && (int) $declared > self::MAX_BODY_BYTES)) {
                return Response::error('This request is too large', 413);
            }
            if (strtolower(trim(explode(';', (string) $request->getHeader('Content-Type'), 2)[0])) !== 'application/json') {
                return Response::error('This request must be sent as JSON', 415);
            }

            if (!$this->originAllowed((string) $request->getHeader('Origin'), $host)) {
                return Response::error('Sign-in cannot be finished from this site', 403);
            }

            if (!($this->mayOfferSignIn)($route['name'], $route['installed'])) {
                ScrubbedErrorLog::write('[SignInExchangeGate] refused: ' . $route['name'] . ' came from a store and has no live Verified mark, so it may not offer a sign-in');

                return Response::error('This plugin may not offer sign-in on this server', 403, ['reason' => 'plugin_not_verified']);
            }
        } catch (\Throwable $e) {
            // The class only: nothing from the request belongs in a log line here.
            ScrubbedErrorLog::write('[SignInExchangeGate] the check failed: ' . $e::class);

            return Response::error('Sign-in is temporarily unavailable', 503);
        }

        $request->setAttribute(PluginPublicRoutes::TOKEN_ATTRIBUTE, true);

        return $next($request);
    }

    private function originAllowed(string $origin, string $host): bool
    {
        $origin = strtolower(trim($origin));
        if ($origin === '') {
            return true;
        }
        if ($host !== '' && in_array($origin, ['https://' . $host, 'http://' . $host], true)) {
            return true;
        }

        return PublicFormOrigins::allows($origin, [], $this->instanceOrigins !== null ? ($this->instanceOrigins)() : Cors::allowedOriginsFromEnv());
    }

    /** The same answer that no cache keeps and that sets no cookie, whatever the handler asked for. */
    private static function uncached(Response $response): Response
    {
        $headers = [];
        foreach ($response->getHeaders() as $name => $value) {
            if (!in_array(strtolower((string) $name), ['set-cookie', 'cache-control', 'pragma', 'expires', 'etag', 'last-modified'], true)) {
                $headers[$name] = $value;
            }
        }

        return new Response($response->getStatusCode(), $response->getBody(), $headers + ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }
}
