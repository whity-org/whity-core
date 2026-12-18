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
        $statement = $this->db->prepare(
            'SELECT provider, model, COUNT(*) AS calls,
                    COALESCE(SUM(input_tokens), 0) AS input_tokens,
                    COALESCE(SUM(output_tokens), 0) AS output_tokens,
                    COALESCE(SUM(cache_read_tokens), 0) AS cache_read_tokens,
                    COALESCE(SUM(cache_write_tokens), 0) AS cache_write_tokens
               FROM ai_usage
              WHERE tenant_id = :tenant_id AND created_at >= :since
              GROUP BY provider, model
              ORDER BY provider, model'
        );
        $statement->execute([':tenant_id' => $tenantId, ':since' => $since]);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'provider' => (string) $row['provider'],
                'model' => (string) $row['model'],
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
