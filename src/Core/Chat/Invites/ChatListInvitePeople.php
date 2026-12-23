<?php

declare(strict_types=1);

namespace Whity\Core\Chat\Invites;

use PDO;
use Whity\Core\Chat\Lists\ChatListCopy;
use Whity\Core\Db\DbBool;
use Whity\Core\Identity\EmailAddress;
use Whity\Core\Identity\InvitationService;
use Whity\Sdk\Chat\ChatListInvitee;

/**
 * The people a plugin names for one list, and for each whether they have an
 * account here, were invited, or may be invited now (WHIT-1749, design section
 * 51 §11). Read by the manager's page and again just before each email.
 *
 * @phpstan-type Person array{key: string, name: string, email: string, state: 'account'|'waiting'|'invited'|'not_invited', can: 'new'|'again'|null, allowed: bool}
 */
final class ChatListInvitePeople
{
    /** One email for each person and list in this many days… */
    public const EVERY_DAYS = 7;
    /** …and this many in all. */
    public const TIMES = 3;

    public function __construct(private readonly PDO $db)
    {
    }

    /** What the rows keep instead of the address. */
    public static function hash(string $email): string
    {
        return hash('sha256', EmailAddress::normalise($email));
    }

    /**
     * @param iterable<mixed> $invitees what the plugin answered
     * @param list<string>|null $domains the only ones to invite at; null for any address, and an empty list lets nobody in
     * @param bool            $sending  just before an email: what waits doesn't count, so that it can go
     * @return array<string, Person> by address, each address once
     */
    public function on(int $tenantId, int $listId, iterable $invitees, ?array $domains, bool $sending = false): array
    {
        /** @var array<string, ChatListInvitee> $all */
        $all = [];
        foreach ($invitees as $one) {
            if ($one instanceof ChatListInvitee) {
                $all[EmailAddress::normalise($one->email)] ??= $one;
            }
            if (count($all) > ChatListCopy::MAX_PEOPLE) {
                throw new \LengthException('The plugin named more than ' . ChatListCopy::MAX_PEOPLE . ' people for one list.');
            }
        }

        $out = [];
        foreach (array_chunk($all, 500, true) as $some) {
            $out += $this->some($tenantId, $listId, $some, $domains, $sending);
        }

        return $out;
    }

    /**
     * @param non-empty-array<string, ChatListInvitee> $some
     * @param list<string>|null                        $domains
     * @return array<string, Person>
     */
    private function some(int $tenantId, int $listId, array $some, ?array $domains, bool $sending): array
    {
        $emails = array_map(strval(...), array_keys($some));
        $here = $this->here($tenantId, $emails, array_values(array_filter(array_map(static fn (ChatListInvitee $i): ?int => $i->profileId, $some))));
        $turnedAway = $this->turnedAway($tenantId, $emails);
        $invitations = $this->invitations($tenantId, $listId, $emails);
        $mails = $this->mails($tenantId, $listId, $emails, $sending);

        $out = [];
        foreach ($some as $email => $one) {
            $email = (string) $email;
            $mail = $mails[self::hash($email)] ?? ['waiting' => false, 'sent' => 0, 'last' => null];
            $invitation = $invitations[$email] ?? ['pending' => null, 'no' => false];
            $allowed = !isset($turnedAway[$email]) && self::inDomains($email, $domains);
            $can = null;
            if (isset($here['emails'][$email]) || ($one->profileId !== null && isset($here['profiles'][$one->profileId]))) {
                $state = 'account';
            } elseif ($mail['waiting']) {
                $state = 'waiting';
            } else {
                $state = $mail['sent'] > 0 || $invitation['pending'] !== null ? 'invited' : 'not_invited';
                // Somebody else's invitation stays as it is, and so does the
                // answer of a person who said no.
                $free = $invitation['pending'] !== 'others' && !$invitation['no'];
                $soon = $mail['last'] !== null && $mail['last'] > gmdate('Y-m-d H:i:s', time() - self::EVERY_DAYS * 86400);
                if ($allowed && $free && !$soon && $mail['sent'] < self::TIMES) {
                    $can = $mail['sent'] === 0 ? 'new' : 'again';
                }
            }
            $out[$email] = ['key' => $one->key, 'name' => $one->name, 'email' => $email, 'state' => $state, 'can' => $can, 'allowed' => $allowed];
        }

        return $out;
    }

    /** @param list<string>|null $domains */
    private static function inDomains(string $email, ?array $domains): bool
    {
        return $domains === null || in_array(substr($email, (int) strrpos($email, '@') + 1), $domains, true);
    }

    /**
     * Who already belongs to this workspace in any way: active, suspended or
     * staged by an administrator. An address counts once it is confirmed.
     *
     * @param list<string> $emails
     * @param list<int>    $profiles
     * @return array{emails: array<string, true>, profiles: array<int, true>}
     */
    private function here(int $tenantId, array $emails, array $profiles): array
    {
        $out = ['emails' => [], 'profiles' => []];
        $stmt = $this->db->prepare(
            'SELECT DISTINCT LOWER(pe.email) AS email, pe.verified FROM profile_emails pe
               JOIN memberships m ON m.profile_id = pe.profile_id AND m.tenant_id = ?
              WHERE LOWER(pe.email) IN (' . self::marks($emails) . ')'
        );
        $stmt->execute([$tenantId, ...$emails]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (DbBool::of($row['verified'])) {
                $out['emails'][(string) $row['email']] = true;
            }
        }
        if ($profiles !== []) {
            $stmt = $this->db->prepare('SELECT DISTINCT profile_id FROM memberships WHERE tenant_id = ? AND profile_id IN (' . self::marks($profiles) . ')');
            $stmt->execute([$tenantId, ...$profiles]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $out['profiles'][(int) $id] = true;
            }
        }

        return $out;
    }

    /**
     * @param list<string> $emails
     * @return array<string, true> addresses this workspace's sign-up turned away
     */
    private function turnedAway(int $tenantId, array $emails): array
    {
        $stmt = $this->db->prepare("SELECT LOWER(email) FROM customer_signups WHERE tenant_id = ? AND status = 'rejected' AND LOWER(email) IN (" . self::marks($emails) . ')');
        $stmt->execute([$tenantId, ...$emails]);

        return array_fill_keys(array_map(strval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /**
     * `pending`: 'list' when this list's, or another's that ran out, may be
     * replaced; 'others' for one that stays. `no`: they declined this list's
     * invitation, or an administrator withdrew it.
     *
     * @param list<string> $emails
     * @return array<string, array{pending: 'list'|'others'|null, no: bool}>
     */
    private function invitations(int $tenantId, int $listId, array $emails): array
    {
        $stmt = $this->db->prepare(
            'SELECT LOWER(email) AS email, status, expires_at, chat_list_id FROM invitations
              WHERE tenant_id = ? AND LOWER(email) IN (' . self::marks($emails) . ') ORDER BY id'
        );
        $stmt->execute([$tenantId, ...$emails]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $email = (string) $row['email'];
            $out[$email] ??= ['pending' => null, 'no' => false];
            $list = $row['chat_list_id'] === null ? null : (int) $row['chat_list_id'];
            if ($row['status'] === InvitationService::STATUS_PENDING) {
                $live = (string) $row['expires_at'] > gmdate('Y-m-d H:i:s');
                $out[$email]['pending'] = $list === $listId || ($list !== null && !$live) ? 'list' : 'others';
            } elseif ($list === $listId && in_array($row['status'], [InvitationService::STATUS_DECLINED, InvitationService::STATUS_REVOKED], true)) {
                $out[$email]['no'] = true;
            }
        }

        return $out;
    }

    /**
     * @param list<string> $emails
     * @return array<string, array{waiting: bool, sent: int, last: string|null}> by hash. Waiting counts for any list, sent for this one
     */
    private function mails(int $tenantId, int $listId, array $emails, bool $sending): array
    {
        $stmt = $this->db->prepare(
            "SELECT email_hash, state, sent_at, chat_list_id FROM chat_list_invites
              WHERE tenant_id = ? AND state IN ('waiting', 'sent') AND email_hash IN (" . self::marks($emails) . ')'
        );
        $stmt->execute([$tenantId, ...array_map(self::hash(...), $emails)]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $hash = (string) $row['email_hash'];
            $out[$hash] ??= ['waiting' => false, 'sent' => 0, 'last' => null];
            if ($row['state'] === 'waiting') {
                $out[$hash]['waiting'] = !$sending;
            } elseif ((int) $row['chat_list_id'] === $listId) {
                $out[$hash]['sent']++;
                $out[$hash]['last'] = max((string) $out[$hash]['last'], (string) $row['sent_at']);
            }
        }

        return $out;
    }

    /** @param array<mixed> $values */
    private static function marks(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }
}
