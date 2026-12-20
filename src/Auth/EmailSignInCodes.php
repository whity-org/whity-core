<?php

declare(strict_types=1);

namespace Whity\Auth;

use PDO;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * Six-digit codes emailed to sign somebody in without a password (WHIT-1617).
 *
 * A code works once, for ten minutes, for five tries, and only with the handle
 * given to the browser that asked. A new code for an address replaces the last
 * one. Only its hash is stored.
 */
final class EmailSignInCodes
{
    public const SETTING = SettingsRegistry::EMAIL_CODE_SIGN_IN;
    public const TTL_SECONDS = 600;
    public const MAX_ATTEMPTS = 5;

    /** @var \Closure(): int */
    private \Closure $clock;

    /** @param (\Closure(): int)|null $clock Now, as Unix seconds; tests move it. */
    public function __construct(private readonly PDO $pdo, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** Off unless the operator turned it on; a settings read that fails is off. */
    public static function allowed(?SettingsService $settings): bool
    {
        try {
            return $settings !== null && ($settings->getGlobal()[self::SETTING] ?? 'false') === 'true';
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::write('[auth] reading ' . self::SETTING . ' failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Start a sign-in. `$real` false stores a row no code can open, for an
     * address nothing is sent to, so both answer alike. `$tenantId` is the
     * workspace a code from the sign-in page joins (WHIT-1687); a form's code
     * takes its form's.
     *
     * @return array{id: string, code: string}
     */
    public function issue(string $email, ?int $formId, bool $real, ?int $tenantId = null): array
    {
        $now = ($this->clock)();
        $this->pdo->prepare('DELETE FROM email_sign_in_codes WHERE expires_at < ? OR email = ?')->execute([$now, $email]);
        $id = bin2hex(random_bytes(32));
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->pdo->prepare(
            'INSERT INTO email_sign_in_codes (id, code_hash, email, form_id, join_tenant_id, attempts, expires_at) VALUES (?, ?, ?, ?, ?, 0, ?)'
        )->execute([$id, $real ? self::hash($id, $code) : '', $email, $formId, $formId === null ? $tenantId : null, $now + self::TTL_SECONDS]);

        return ['id' => $id, 'code' => $code];
    }

    /**
     * The sign-in a right code opens, or null. A try is counted before the
     * code is compared, so parallel guesses can't exceed the limit. The row
     * stays until {@see self::spend()}.
     *
     * @return array{email: string, tenant_id: int|null}|null The workspace is the form's, else the sign-in page's (WHIT-1687), else null.
     */
    public function check(string $id, string $code): ?array
    {
        $count = $this->pdo->prepare(
            'UPDATE email_sign_in_codes SET attempts = attempts + 1 WHERE id = ? AND attempts < ? AND expires_at >= ?'
        );
        $count->execute([$id, self::MAX_ATTEMPTS, ($this->clock)()]);
        if ($count->rowCount() !== 1) {
            return null;
        }
        // @tenant-guard-ignore: the code names its form, and the form its workspace, or the workspace itself; nobody is signed in yet
        $select = $this->pdo->prepare(
            'SELECT c.code_hash, c.email, COALESCE(f.tenant_id, c.join_tenant_id) AS tenant_id FROM email_sign_in_codes c LEFT JOIN forms f ON f.id = c.form_id WHERE c.id = ?'
        );
        $select->execute([$id]);
        $row = $select->fetch(PDO::FETCH_ASSOC);
        if ($row === false || (string) $row['code_hash'] === '' || !hash_equals((string) $row['code_hash'], self::hash($id, $code))) {
            return null;
        }

        return ['email' => (string) $row['email'], 'tenant_id' => $row['tenant_id'] === null ? null : (int) $row['tenant_id']];
    }

    /** Use the code up. False when another request already did. */
    public function spend(string $id): bool
    {
        $delete = $this->pdo->prepare('DELETE FROM email_sign_in_codes WHERE id = ?');
        $delete->execute([$id]);

        return $delete->rowCount() === 1;
    }

    private static function hash(string $id, string $code): string
    {
        return hash('sha256', $id . ':' . $code);
    }
}
