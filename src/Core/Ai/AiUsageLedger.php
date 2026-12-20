<?php

declare(strict_types=1);

namespace Whity\Core\Ai;

use PDO;
use Whity\Sdk\Ai\ModelReply;

/**
 * The tokens each workspace's model calls used (WHIT-1631), in `ai_usage`
 * (migration 447). Every query binds the workspace. Writing never throws: a
 * count that could not be kept must not lose the answer it counted.
 */
final class AiUsageLedger
{
    /** The columns usage can be grouped by, and the SQL for each. */
    private const GROUPS = [
        'provider' => 'provider',
        'model' => 'model',
        'purpose' => 'purpose',
        'day' => 'DATE(created_at)',
    ];

    public function __construct(private readonly PDO $db)
    {
    }

    public function record(int $tenantId, ModelReply $reply, string $keySource, string $purpose, ?int $agentId, ?int $profileId): void
    {
        try {
            $this->db->prepare(
                'INSERT INTO ai_usage (tenant_id, provider, model, key_source, purpose, agent_id, profile_id,
                                       input_tokens, output_tokens, cache_read_tokens, cache_write_tokens)
                 VALUES (:tenant_id, :provider, :model, :key_source, :purpose, :agent_id, :profile_id,
                         :input, :output, :cache_read, :cache_write)'
            )->execute([
                ':tenant_id' => $tenantId,
                ':provider' => $reply->provider,
                ':model' => substr($reply->model, 0, 100),
                ':key_source' => $keySource,
                ':purpose' => $purpose,
                ':agent_id' => $agentId,
                ':profile_id' => $profileId,
                ':input' => $reply->usage->inputTokens,
                ':output' => $reply->usage->outputTokens,
                ':cache_read' => $reply->usage->cacheReadTokens,
                ':cache_write' => $reply->usage->cacheWriteTokens,
            ]);
        } catch (\PDOException $e) {
            \Whity\Core\Log\ScrubbedErrorLog::write('[AiUsageLedger] could not record usage: ' . $e->getCode());
        }
    }

    /**
     * The workspace's totals per provider and model since a date.
     *
     * @return list<array{provider: string, model: string, calls: int, input_tokens: int, output_tokens: int, cache_read_tokens: int, cache_write_tokens: int}>
     */
    public function totals(int $tenantId, string $since): array
    {
        /** @var list<array{provider: string, model: string, calls: int, input_tokens: int, output_tokens: int, cache_read_tokens: int, cache_write_tokens: int}> */
        return $this->grouped($tenantId, $since, ['provider', 'model']);
    }

    /**
     * The workspace's usage since a date, overall and grouped by provider, by
     * model, by purpose and by day (WHIT-1642, `GET /api/ai/usage`). Days are
     * the server's UTC dates, as `created_at` is stored.
     *
     * @return array{
     *     totals: array{calls: int, input_tokens: int, output_tokens: int, cache_read_tokens: int, cache_write_tokens: int},
     *     by_provider: list<array<string, int|string>>,
     *     by_model: list<array<string, int|string>>,
     *     by_purpose: list<array<string, int|string>>,
     *     by_day: list<array<string, int|string>>
     * }
     */
    public function summary(int $tenantId, string $since): array
    {
        $overall = $this->grouped($tenantId, $since, []);
        $totals = $overall[0] ?? [];

        return [
            'totals' => [
                'calls' => (int) ($totals['calls'] ?? 0),
                'input_tokens' => (int) ($totals['input_tokens'] ?? 0),
                'output_tokens' => (int) ($totals['output_tokens'] ?? 0),
                'cache_read_tokens' => (int) ($totals['cache_read_tokens'] ?? 0),
                'cache_write_tokens' => (int) ($totals['cache_write_tokens'] ?? 0),
            ],
            'by_provider' => $this->grouped($tenantId, $since, ['provider']),
            'by_model' => $this->grouped($tenantId, $since, ['provider', 'model']),
            'by_purpose' => $this->grouped($tenantId, $since, ['purpose']),
            'by_day' => $this->grouped($tenantId, $since, ['day']),
        ];
    }

    /**
     * One query for every grouping: the columns come from {@see self::GROUPS}
     * only, never from the caller's input.
     *
     * @param list<'provider'|'model'|'purpose'|'day'> $by
     * @return list<array<string, int|string>>
     */
    private function grouped(int $tenantId, string $since, array $by): array
    {
        $select = [];
        foreach ($by as $name) {
            $select[] = self::GROUPS[$name] . ' AS ' . $name;
        }
        $groupBy = $by === [] ? '' : ' GROUP BY ' . implode(', ', array_map(static fn (string $name): string => self::GROUPS[$name], $by))
            . ' ORDER BY ' . implode(', ', array_map(static fn (string $name): string => self::GROUPS[$name], $by));
        $statement = $this->db->prepare(
            'SELECT ' . implode('', array_map(static fn (string $column): string => $column . ', ', $select)) . 'COUNT(*) AS calls,
                    COALESCE(SUM(input_tokens), 0) AS input_tokens,
                    COALESCE(SUM(output_tokens), 0) AS output_tokens,
                    COALESCE(SUM(cache_read_tokens), 0) AS cache_read_tokens,
                    COALESCE(SUM(cache_write_tokens), 0) AS cache_write_tokens
               FROM ai_usage
              WHERE tenant_id = :tenant_id AND created_at >= :since' . $groupBy
        );
        $statement->execute([':tenant_id' => $tenantId, ':since' => $since]);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out = [];
            foreach ($by as $name) {
                $out[$name] = (string) $row[$name];
            }
            $rows[] = $out + [
                'calls' => (int) $row['calls'],
                'input_tokens' => (int) $row['input_tokens'],
                'output_tokens' => (int) $row['output_tokens'],
                'cache_read_tokens' => (int) $row['cache_read_tokens'],
                'cache_write_tokens' => (int) $row['cache_write_tokens'],
            ];
        }

        return $rows;
    }
}
