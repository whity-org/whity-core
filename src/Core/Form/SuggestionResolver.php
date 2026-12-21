<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use PDO;

/**
 * {@see AnswerSuggestions} for ONE person: what their account says, and what they sent
 * from this form last time. Only their own: with no profile, neither is looked up.
 *
 * Resolved each time the form is drawn, like {@see PrefillResolver}, and asked for only
 * when a question on the form uses it. Worker-safe.
 */
final class SuggestionResolver
{
    public function __construct(private readonly PDO $db, private readonly PrefillResolver $prefill)
    {
    }

    /**
     * @param list<array<string, mixed>> $fields The questions this person is asked.
     * @return array<string, array{rules: list<array<string, mixed>>, quick: list<array<string, mixed>>}>
     */
    public function forFields(int $tenantId, ?int $profileId, int $formId, array $fields): array
    {
        $accounts = [];
        $last = null;

        return AnswerSuggestions::forPage(
            $fields,
            function (string $source) use ($tenantId, $profileId, &$accounts): ?string {
                return $profileId === null ? null : $accounts[$source] ??= $this->prefill->resolveOne($tenantId, $profileId, $source);
            },
            function () use ($tenantId, $profileId, $formId, &$last): array {
                return $last ??= $profileId === null ? [] : $this->lastSent($tenantId, $profileId, $formId);
            },
        );
    }

    /** @return array<string, mixed> */
    private function lastSent(int $tenantId, int $profileId, int $formId): array
    {
        $stmt = $this->db->prepare(
            'SELECT data FROM form_submissions
              WHERE tenant_id = :tenant_id AND form_id = :form_id AND submitted_by_profile_id = :profile_id
              ORDER BY submitted_at DESC, id DESC
              LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':form_id' => $formId, ':profile_id' => $profileId]);
        $data = json_decode((string) $stmt->fetchColumn(), true);

        return is_array($data) ? $data : [];
    }
}
