<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

use PDO;

/**
 * What a person is called, and whether they still have to be asked (WHIT-1980).
 *
 * An invited person used to be called by the part of their address before the @,
 * everywhere, and could not change it. Their own word wins over everybody's;
 * a name somebody else brought (their sign-in, whoever invited them) is used and
 * confirmed once; and somebody with no name at all is asked once.
 */
final class ChosenName
{
    public const BY_PERSON = 'person';
    public const BY_PROVIDER = 'provider';
    public const BY_INVITER = 'inviter';
    public const SKIPPED = 'skipped';

    public const MAX_LENGTH = 100;

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * One line of readable text, or null when nothing usable is left. Characters
     * nobody sees go, apart from the joiners some scripts write names with: a
     * direction mark could make a name read as somebody else's.
     */
    public static function clean(mixed $raw): ?string
    {
        if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) {
            return null;
        }
        $line = (string) preg_replace('/[\s\p{Z}]+/u', ' ', $raw);
        $name = trim((string) preg_replace('/(?![\x{200C}\x{200D}])\p{C}/u', '', $line));

        return preg_match('/[\p{L}\p{N}]/u', $name) === 1 && mb_strlen($name) <= self::MAX_LENGTH ? $name : null;
    }

    /** @param string $name already {@see self::clean()} */
    public function set(int $profileId, string $name, string $from): void
    {
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $this->db->prepare('UPDATE profiles SET display_name = ?, name_from = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$name, $from, $profileId]);
    }

    /** They were asked and left it as it is: nobody asks again. */
    public function skip(int $profileId): void
    {
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $this->db->prepare('UPDATE profiles SET name_from = ? WHERE id = ? AND (name_from IS NULL OR name_from <> ?)')
            ->execute([self::SKIPPED, $profileId, self::BY_PERSON]);
    }

    public function of(int $profileId): string
    {
        return $this->row($profileId)['name'];
    }

    /**
     * The one question this person still gets: `ask` for somebody with no name,
     * `confirm` for a name somebody else brought. Null: nothing to ask.
     *
     * @return array{kind: 'ask'|'confirm', name: string}|null
     */
    public function question(int $profileId): ?array
    {
        ['name' => $name, 'from' => $from] = $this->row($profileId);
        if ($from === self::BY_PROVIDER || $from === self::BY_INVITER) {
            return ['kind' => 'confirm', 'name' => $name];
        }

        return $from === null && ($name === '' || $this->isAnAddress($profileId, $name)) ? ['kind' => 'ask', 'name' => ''] : null;
    }

    /** The name they go by already, or null when it is only the start of an address. */
    public function real(int $profileId): ?string
    {
        $name = $this->of($profileId);

        return $name === '' || $this->isAnAddress($profileId, $name) ? null : $name;
    }

    /** @return array{name: string, from: string|null} */
    private function row(int $profileId): array
    {
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $stmt = $this->db->prepare('SELECT display_name, name_from FROM profiles WHERE id = ?');
        $stmt->execute([$profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false
            ? ['name' => '', 'from' => self::SKIPPED]
            : ['name' => trim((string) $row['display_name']), 'from' => $row['name_from'] === null ? null : (string) $row['name_from']];
    }

    /** The name is only one of their addresses, or its part before the @. */
    private function isAnAddress(int $profileId, string $name): bool
    {
        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
        $stmt = $this->db->prepare('SELECT email FROM profile_emails WHERE profile_id = ?');
        $stmt->execute([$profileId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $email) {
            if ($name === (string) $email || $name === strstr((string) $email, '@', true)) {
                return true;
            }
        }

        return false;
    }
}
