<?php

declare(strict_types=1);

namespace Whity\Core\Setup;

use PDO;
use Whity\Core\RateLimit\ClientIp;

/**
 * Do recent sign-ins from several people all carry one private address?
 *
 * Then the app records the address of the proxy or web app in front of it, not
 * the visitor's, and every limit per address is shared by everybody: a class
 * signing in together can lock itself out (WHIT-1760).
 *
 * Read from what was recorded, so it catches any set-up that ends this way,
 * whatever the settings say.
 */
final class VisitorAddressCheck
{
    /** The app ignores what the proxy says. */
    public const NOT_TRUSTED = 'visitor_address.not_trusted';
    /** The proxy is trusted but doesn't say who the visitor is. */
    public const NOT_SENT = 'visitor_address.not_sent';

    private const SIGN_INS = 20;
    private const DAYS = 7;
    private const PEOPLE = 3;
    /** A container's address changes when it is recreated, so two can still be one proxy. */
    private const ADDRESSES = 2;

    /** @param array<string, string>|null $env */
    public function __construct(private readonly PDO $pdo, private readonly ?array $env = null)
    {
    }

    public function run(): ?SetupCheck
    {
        $since = gmdate('Y-m-d H:i:s', time() - self::DAYS * 86400);
        // @tenant-guard-ignore: a check of the whole installation for its operator; only an address and a count leave it
        $rows = $this->pdo->prepare(
            "SELECT actor_user_id, ip_address FROM audit_log
              WHERE action = 'auth.login.success' AND created_at >= :since
                AND actor_user_id IS NOT NULL AND ip_address IS NOT NULL
              ORDER BY id DESC LIMIT " . self::SIGN_INS
        );
        $rows->execute(['since' => $since]);

        $people = $addresses = [];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ip = (string) $row['ip_address'];
            if (!self::isPrivate($ip)) {
                return null;
            }
            $people[(int) $row['actor_user_id']] = true;
            $addresses[$ip] ??= true;
        }
        if (count($people) < self::PEOPLE || count($addresses) > self::ADDRESSES) {
            return null;
        }

        $latest = (string) array_key_first($addresses);
        $values = ['people' => count($people), 'address' => $latest];
        $problem = sprintf(
            'The last sign-ins, from %d people, were all recorded under a private address (%s). That is the web app or proxy in front of this app, not the visitors, so limits per address are shared by everybody.',
            count($people),
            $latest,
        );

        return ClientIp::trustsAddress($latest, $this->env)
            ? new SetupCheck(
                self::NOT_SENT,
                $problem,
                'Set TRUSTED_PROXY_HOPS on the web container to the number of proxies in front of it: 1 for a tunnel or one reverse proxy. A proxy that sends /api straight to this app must set X-Whity-Client-Ip itself.',
                $values,
            )
            : new SetupCheck(
                self::NOT_TRUSTED,
                $problem,
                'Set WHITY_TRUSTED_PROXIES on this app to the name or address of the container that sends it requests, such as web. Also set TRUSTED_PROXY_HOPS on the web container to the number of proxies in front of it: 1 for a tunnel or one reverse proxy.',
                $values,
            );
    }

    private static function isPrivate(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}
