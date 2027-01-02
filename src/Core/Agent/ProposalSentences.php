<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use Closure;
use PDO;
use Throwable;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Http\Validation\Field;

/**
 * What a proposal about a person asks for, as one sentence in English and Arabic
 * (WHIT-2341): "Invite sara@example.com as Reviewer" instead of "Invite someone to
 * your workspace by email". It takes the place of the operation's name on a card.
 *
 * Worked out on read from the operation's route and what the call carries, like
 * {@see ProposalSubjects}, so an edit on the card and a renamed role are followed.
 * Anything it can't say in full has no sentence, and the card keeps the name.
 *
 * TENANCY: people, roles and invitations are read in the proposal's workspace
 * only, so an id copied from another workspace names nobody. A connected app that
 * reads its person's inbox is never told a private person's name.
 */
final class ProposalSentences
{
    /** Paths as {@see ProposalSubjects::plainPath()} writes them, after their method. */
    private const INVITE = 'POST /api/invitations';
    private const RESEND = 'POST /api/invitations/{id}/resend';
    private const REVOKE = 'DELETE /api/invitations/{id}';
    private const MAKE_STAFF = 'POST /api/users/{id}/make-staff';
    private const ADD_ROLE = 'POST /api/users/{id}/memberships';

    /** The role somebody gets when the call names none, as the invitation itself does it. */
    private const DEFAULT_ROLE = 'user';

    /**
     * @param Closure(string): ?string $routeOf  tool name => the path of the route it runs, or null
     * @param Closure(string): ?string $methodOf tool name => its method, or null
     * @param (Closure(string, string, int): string)|null $roleName a role's stored name, a language and a workspace => what it is called there
     */
    public function __construct(
        private readonly PDO $db,
        private readonly Closure $routeOf,
        private readonly Closure $methodOf,
        private readonly ?Closure $roleName = null,
    ) {
    }

    /**
     * Never throws: without a sentence the card shows the operation's name.
     *
     * @param array<string, mixed> $proposal
     * @return array{en: string, ar: string}|null
     */
    public function of(int $tenantId, array $proposal): ?array
    {
        if (($proposal['item_list'] ?? null) !== null) {
            return null;
        }
        $tool      = (string) ($proposal['tool'] ?? '');
        $path      = ($this->routeOf)($tool);
        $arguments = is_array($proposal['arguments'] ?? null) ? $proposal['arguments'] : [];
        if ($path === null) {
            return null;
        }
        try {
            return match (strtoupper((string) ($this->methodOf)($tool)) . ' ' . ProposalSubjects::plainPath($path)) {
                self::INVITE     => $this->invite($tenantId, $arguments),
                self::RESEND     => $this->aboutInvitation($tenantId, $arguments, 'Send the invitation to %s again', 'إرسال الدعوة إلى %s مرة أخرى'),
                self::REVOKE     => $this->aboutInvitation($tenantId, $arguments, 'Take back the invitation to %s', 'سحب الدعوة الموجّهة إلى %s'),
                self::MAKE_STAFF => $this->aboutPerson($tenantId, $arguments, 'Make %s staff as %s', 'نقل %s إلى الفريق بدور %s'),
                // With a workspace named, the role and the person may be another workspace's.
                self::ADD_ROLE   => isset($arguments['tenant_id']) ? null : $this->aboutPerson($tenantId, $arguments, 'Also give %s the role %s', 'منح %s دور %s أيضًا'),
                default          => null,
            };
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure("[ProposalSentences] tenant {$tenantId}", $e);

            return null;
        }
    }

    /**
     * The card with its sentence in place of the operation's name, wherever an app reads it.
     *
     * @param array<string, mixed> $card
     * @param array<string, mixed> $proposal
     * @return array<string, mixed>
     */
    public function onto(array $card, int $tenantId, array $proposal): array
    {
        $sentence = $this->of($tenantId, $proposal);
        if ($sentence === null) {
            return $card;
        }
        $card['summary'] = $sentence['en'];
        if (is_array($card['toolInfo'] ?? null)) {
            $card['toolInfo'] = ['plainName' => $sentence['en'], 'plainNameAr' => $sentence['ar']] + $card['toolInfo'];
        }

        return $card;
    }

    /**
     * What an invitation sends, with the role and the unit by name instead of by
     * number. Every argument keeps a row, so nothing that is sent goes unseen.
     *
     * @param array<string, mixed> $arguments
     * @return list<array{label: string, after: mixed}>|null
     */
    public function invitationRows(int $tenantId, array $arguments): ?array
    {
        try {
            $rows = [];
            foreach ($arguments as $key => $value) {
                $named = match ($key) {
                    'role_id', 'role' => $this->role($tenantId, $value),
                    'ou_id'           => $this->unit($tenantId, $value),
                    default           => null,
                };
                $rows[] = $named === null
                    ? ['label' => (string) $key, 'after' => $value]
                    : ['label' => $key === 'ou_id' ? 'ou' : 'role', 'after' => $named];
            }

            return $rows === [] ? null : $rows;
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure("[ProposalSentences] tenant {$tenantId}", $e);

            return null;
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{en: string, ar: string}|null
     */
    private function invite(int $tenantId, array $arguments): ?array
    {
        $email = $arguments['email'] ?? null;
        // One that replaces another keeps that one's role, which the call doesn't name.
        if (!is_string($email) || !Field::isEmail(trim($email)) || isset($arguments['replaces'])) {
            return null;
        }

        return $this->said($tenantId, 'Invite %s as %s', 'دعوة %s بدور %s', trim($email), $this->role($tenantId, self::roleIn($arguments) ?? self::DEFAULT_ROLE));
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{en: string, ar: string}|null
     */
    private function aboutPerson(int $tenantId, array $arguments, string $en, string $ar): ?array
    {
        $id   = ProposalSubjects::idOf($arguments);
        $role = self::roleIn($arguments);
        if ($id === null || $role === null) {
            return null;
        }
        $stmt = $this->db->prepare(
            'SELECT p.display_name FROM profiles p
              WHERE p.id = :id AND EXISTS (SELECT 1 FROM memberships m WHERE m.profile_id = p.id AND m.tenant_id = :tenant_id' . PrivatePeople::leaveOut('m.profile_id', 'm.tenant_id') . ')'
        );
        $stmt->execute([':id' => $id, ':tenant_id' => $tenantId]);

        return $this->said($tenantId, $en, $ar, ProposalDoubts::line($stmt->fetchColumn()), $this->role($tenantId, $role));
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{en: string, ar: string}|null
     */
    private function aboutInvitation(int $tenantId, array $arguments, string $en, string $ar): ?array
    {
        $stmt = $this->db->prepare('SELECT email FROM invitations WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute([':id' => ProposalSubjects::idOf($arguments) ?? 0, ':tenant_id' => $tenantId]);
        $email = ProposalDoubts::line($stmt->fetchColumn());

        return $email === null ? null : ['en' => sprintf($en, $email), 'ar' => sprintf($ar, self::apart($email))];
    }

    /** @return array{en: string, ar: string}|null */
    private function said(int $tenantId, string $en, string $ar, ?string $who, ?string $role): ?array
    {
        if ($who === null || $role === null) {
            return null;
        }

        return [
            'en' => sprintf($en, $who, $this->called($tenantId, $role, 'en')),
            'ar' => sprintf($ar, self::apart($who), self::apart($this->called($tenantId, $role, 'ar'))),
        ];
    }

    /** @param array<string, mixed> $arguments */
    private static function roleIn(array $arguments): mixed
    {
        $role = $arguments['role_id'] ?? $arguments['role'] ?? null;

        return $role === '' ? null : $role;
    }

    /** The stored name of a role this workspace may give, by its number or its name. */
    private function role(int $tenantId, mixed $ref): ?string
    {
        $byId = is_int($ref) || (is_string($ref) && ctype_digit($ref));
        if (!$byId && !is_string($ref)) {
            return null;
        }
        $stmt = $this->db->prepare(
            'SELECT name FROM roles WHERE ' . ($byId ? 'id' : 'name') . ' = :ref AND (tenant_id IS NULL OR tenant_id = :tenant_id) LIMIT 1'
        );
        $stmt->execute([':ref' => $byId ? (int) $ref : $ref, ':tenant_id' => $tenantId]);

        return ProposalDoubts::line($stmt->fetchColumn());
    }

    private function unit(int $tenantId, mixed $ref): ?string
    {
        $stmt = $this->db->prepare('SELECT name FROM organizational_units WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute([':id' => is_numeric($ref) ? (int) $ref : 0, ':tenant_id' => $tenantId]);

        return ProposalDoubts::line($stmt->fetchColumn());
    }

    /** What people call a role: its translation, else its stored name without the underscores, as the website has it. */
    private function called(int $tenantId, string $role, string $language): string
    {
        $name = $this->roleName === null ? $role : ($this->roleName)($role, $language, $tenantId);

        return $name === $role && str_contains($role, '_') ? ucfirst(trim((string) preg_replace('/_+/', ' ', $role))) : $name;
    }

    /** A name or an address that keeps its own direction inside an Arabic sentence. */
    private static function apart(string $text): string
    {
        return "\u{2068}{$text}\u{2069}";
    }
}
