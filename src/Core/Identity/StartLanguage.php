<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

use PDO;

/**
 * The language an account without one starts in: the one its person signed up,
 * was invited or chose to sign in in. Without it the account has none, and what the server words for
 * them (a ready setup, a card on their Home, an email) is in the default
 * language until they choose one.
 */
final class StartLanguage
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * A language they already chose, or one that is not on offer, changes
     * nothing. The code may come straight from a request.
     */
    public function set(int $profileId, mixed $code): void
    {
        if (!is_string($code) || preg_match('/\A[A-Za-z]{2,3}(-[A-Za-z0-9]{2,6})?\z/', $code) !== 1) {
            return;
        }
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $this->db->prepare(
            'UPDATE profiles SET language_code = :code
              WHERE id = :id AND language_code IS NULL
                AND EXISTS (SELECT 1 FROM languages l WHERE l.code = :wanted AND l.enabled = true)'
        )->execute([':code' => $code, ':id' => $profileId, ':wanted' => $code]);
    }
}
