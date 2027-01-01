<?php

declare(strict_types=1);

namespace Whity\Core\ProblemReports;

/**
 * Whose page a visitor is on when they report a problem without signing in
 * (WHIT-2180).
 *
 * The answer comes from the page's own key, looked up the way that page looks
 * it up, or from the address of a workspace's own site. Never from anything in
 * the report: a visitor can't choose who receives it. A page that belongs to no
 * workspace has none, and the system workspace is never the answer.
 */
final class PublicPageWorkspace
{
    /**
     * @param array<string, \Closure(string): ?int>  $byKey    page => the workspace its key or secret link names
     * @param array<string, \Closure(int): bool>     $byHandle page => whether the workspace with the handle in the address has this page
     * @param \Closure(string): ?int                 $ofHandle
     * @param \Closure(string): ?int                 $ofHost
     */
    public function __construct(
        private readonly array $byKey,
        private readonly array $byHandle,
        private readonly \Closure $ofHandle,
        private readonly \Closure $ofHost,
    ) {
    }

    /** @param string|null $page null for a page that only the site's address names, such as its sign-in */
    public function find(?string $page, string $key, string $host): ?int
    {
        if ($page === null) {
            $tenantId = ($this->ofHost)($host);
        } elseif (isset($this->byKey[$page])) {
            $tenantId = ($this->byKey[$page])($key);
        } elseif (isset($this->byHandle[$page])) {
            $handle = strtolower($key);
            $tenantId = preg_match('/^[a-z0-9][a-z0-9-]{0,254}$/D', $handle) === 1 ? ($this->ofHandle)($handle) : null;
            $site = ($this->ofHost)($host);
            if ($tenantId === null || ($site !== null && $site !== $tenantId) || $tenantId <= 0 || !($this->byHandle[$page])($tenantId)) {
                return null;
            }
        } else {
            return null;
        }

        return $tenantId === null || $tenantId <= 0 ? null : $tenantId;
    }
}
