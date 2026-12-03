<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use Whity\Sdk\Http\Outbound\AddressPolicy;
use Whity\Sdk\Http\Outbound\HttpClient;
use Whity\Sdk\Http\Outbound\HttpFailure;
use Whity\Sdk\Http\Outbound\HttpResponse;
use Whity\Sdk\Http\Outbound\StreamHttpClient;

/**
 * What a web address is about (design section 47 §6, WHIT-1502): its title, the
 * name of the site and a picture, from the page's own words for that (Open
 * Graph, the Twitter card, then `<title>`).
 *
 * Anyone who writes in a chat chooses the address, so it is never trusted: only
 * public addresses on the usual web ports, checked again at every redirect and
 * for the picture; small answers; and a picture is kept only when its bytes are
 * one of the kinds browsers show.
 */
final class LinkPage
{
    private const MAX_PAGE = 3_000_000;
    private const MAX_PICTURE = 1_500_000;
    private const MAX_REDIRECTS = 4;
    private const MAX_SIDE = 8000;
    private const PICTURES = [IMAGETYPE_JPEG => ['image/jpeg', 'jpg'], IMAGETYPE_PNG => ['image/png', 'png'], IMAGETYPE_WEBP => ['image/webp', 'webp'], IMAGETYPE_GIF => ['image/gif', 'gif']];

    private readonly HttpClient $pages;
    private readonly HttpClient $pictures;

    /** @param HttpClient|null $http for tests; one that reaches public addresses alone when null */
    public function __construct(?HttpClient $http = null)
    {
        $this->pages = $http ?? new StreamHttpClient(6, self::MAX_PAGE, true, AddressPolicy::publicOnly());
        $this->pictures = $http ?? new StreamHttpClient(6, self::MAX_PICTURE, true, AddressPolicy::publicOnly());
    }

    /** @return array{title: string, site: string, picture: array{bytes: string, type: string, ext: string}|null}|null null when there is nothing to show */
    public function read(string $url): ?array
    {
        $got = $this->get($this->pages, $url, 'text/html,application/xhtml+xml,image/*;q=0.8');
        if ($got === null) {
            return null;
        }
        [$at, $answer] = $got;
        $type = strtolower(trim(explode(';', $answer->headers['content-type'] ?? '')[0]));
        $host = (string) preg_replace('/^www\./', '', (string) parse_url($at, PHP_URL_HOST));
        if (str_starts_with($type, 'image/')) {
            $picture = self::picture($answer->body);

            return $picture === null ? null : ['title' => self::words(rawurldecode(basename((string) parse_url($at, PHP_URL_PATH))), 300), 'site' => self::words($host, 100), 'picture' => $picture];
        }
        if ($type !== 'text/html' && $type !== 'application/xhtml+xml') {
            return null;
        }
        $found = self::meta($answer->body, $answer->headers['content-type'] ?? '');
        $title = self::words($found['og:title'] ?? $found['twitter:title'] ?? $found['title'] ?? '', 300);
        if ($title === '') {
            return null;
        }
        $picture = null;
        $src = $found['og:image:secure_url'] ?? $found['og:image:url'] ?? $found['og:image'] ?? $found['twitter:image'] ?? $found['twitter:image:src'] ?? '';
        $src = $src === '' ? null : self::resolve($at, $src);
        if ($src !== null) {
            $shown = $this->get($this->pictures, $src, 'image/*');
            $picture = $shown === null ? null : self::picture($shown[1]->body);
        }

        return ['title' => $title, 'site' => self::words($found['og:site_name'] ?? '', 100) ?: self::words($host, 100), 'picture' => $picture];
    }

    /** @return array{string, HttpResponse}|null the address it ended at, and its answer */
    private function get(HttpClient $http, string $url, string $accept): ?array
    {
        for ($i = 0; $i <= self::MAX_REDIRECTS; $i++) {
            $url = self::address($url);
            if ($url === null) {
                return null;
            }
            try {
                $answer = $http->send('GET', $url, ['Accept' => $accept, 'Accept-Language' => 'en,ar;q=0.8', 'User-Agent' => 'Mozilla/5.0 (compatible; WhityLinkPreview/1.0)']);
            } catch (HttpFailure) {
                return null;
            }
            if ($answer->status >= 200 && $answer->status < 300) {
                return [$url, $answer];
            }
            $next = $answer->headers['location'] ?? '';
            if ($answer->status < 300 || $answer->status >= 400 || $next === '') {
                return null;
            }
            $url = self::resolve($url, $next);
            if ($url === null) {
                return null;
            }
        }

        return null;
    }

    /** The address as it is asked for, or null when Whity doesn't look there. */
    public static function address(string $url): ?string
    {
        $url = (string) preg_replace('/#.*$/s', '', trim($url));
        $parts = parse_url($url);
        if (!is_array($parts) || strlen($url) > 2000) {
            return null;
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $port = $parts['port'] ?? null;
        if (!in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])
            || ($port !== null && $port !== ($scheme === 'https' ? 443 : 80)) || !str_contains($host, '.')) {
            return null;
        }
        if (preg_match('/[^\x21-\x7e]/', $host) === 1) {
            $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($host) : false;
            if (!is_string($ascii)) {
                return null;
            }
            $host = $ascii;
        }
        $rest = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');

        return $scheme . '://' . $host . preg_replace_callback('/[^\x21-\x7e]/', static fn (array $m): string => rawurlencode($m[0]), $rest);
    }

    private static function resolve(string $base, string $to): ?string
    {
        $to = trim($to);
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $to) === 1) {
            return $to;
        }
        $scheme = (string) parse_url($base, PHP_URL_SCHEME);
        $root = $scheme . '://' . parse_url($base, PHP_URL_HOST);
        if (str_starts_with($to, '//')) {
            return $scheme . ':' . $to;
        }
        if (str_starts_with($to, '/')) {
            return $root . $to;
        }
        $path = parse_url($base, PHP_URL_PATH);
        $folder = is_string($path) ? substr($path, 0, (int) strrpos($path, '/')) : '';

        return $to === '' ? null : $root . $folder . '/' . $to;
    }

    /** @return array<string, string> the first of each meta tag, and the page's `title` */
    private static function meta(string $html, string $contentType): array
    {
        $charset = preg_match('/charset\s*=\s*["\']?([A-Za-z0-9_.:-]+)/i', $contentType, $m) === 1 ? $m[1] : null;
        try {
            $page = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR, $charset);
        } catch (\Throwable) {
            try {
                // A charset nobody knows: let the page say it itself.
                $page = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
            } catch (\Throwable) {
                return [];
            }
        }
        $found = [];
        foreach ($page->getElementsByTagName('meta') as $tag) {
            $name = strtolower(trim((string) ($tag->getAttribute('property') ?? $tag->getAttribute('name') ?? '')));
            $value = trim((string) ($tag->getAttribute('content') ?? ''));
            if ($name !== '' && $value !== '' && !isset($found[$name])) {
                $found[$name] = $value;
            }
        }
        if (!isset($found['title']) && trim($page->title) !== '') {
            $found['title'] = $page->title;
        }

        return $found;
    }

    /** @return array{bytes: string, type: string, ext: string}|null */
    private static function picture(string $bytes): ?array
    {
        $size = $bytes === '' || strlen($bytes) > self::MAX_PICTURE ? false : @getimagesizefromstring($bytes);
        if ($size === false || !isset(self::PICTURES[$size[2]]) || $size[0] < 32 || $size[1] < 32 || $size[0] > self::MAX_SIDE || $size[1] > self::MAX_SIDE) {
            return null;
        }
        [$type, $ext] = self::PICTURES[$size[2]];

        return ['bytes' => $bytes, 'type' => $type, 'ext' => $ext];
    }

    private static function words(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/[\s\p{C}]+/u', ' ', mb_scrub($text, 'UTF-8')));

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
    }
}
