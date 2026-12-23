<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

/**
 * Mail services anybody can open an address at. A domain on this list says
 * nothing about where somebody belongs, so it is never offered as a
 * workspace's own (WHIT-1749). It is for suggestions only, not a check: no
 * list of these is ever complete.
 */
final class PublicMailDomains
{
    private const ALL = [
        'gmail.com', 'googlemail.com',
        'outlook.com', 'hotmail.com', 'live.com', 'msn.com',
        'icloud.com', 'me.com', 'mac.com',
        'aol.com', 'gmx.com', 'gmx.net', 'gmx.de', 'web.de', 'mail.com', 'email.com', 'inbox.com',
        'proton.me', 'protonmail.com', 'pm.me', 'tuta.com', 'tutanota.com', 'fastmail.com', 'hey.com', 'zoho.com',
        'yandex.com', 'yandex.ru', 'mail.ru', 'qq.com', '163.com', '126.com', 'naver.com',
        'maktoob.com', 'orange.fr', 'free.fr', 'laposte.net', 'libero.it',
        'privaterelay.appleid.com', 'duck.com', 'mailinator.com',
    ];

    /** These have a domain for each country, like yahoo.co.uk and hotmail.fr. */
    private const EVERYWHERE = ['yahoo', 'ymail', 'rocketmail', 'hotmail', 'outlook', 'live'];

    public static function has(string $domain): bool
    {
        $domain = strtolower(trim($domain, " .\t"));

        return in_array($domain, self::ALL, true) || in_array(explode('.', $domain)[0], self::EVERYWHERE, true);
    }
}
