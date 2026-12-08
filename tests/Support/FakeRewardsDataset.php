<?php

declare(strict_types=1);

namespace Tests\Support;

use Whity\Sdk\Feed\Dataset;
use Whity\Sdk\Feed\Field;
use Whity\Sdk\Feed\Request;

/**
 * A plugin's feed dataset in memory (SDK 1.203, WHIT-1554): loyalty rewards
 * handed over, by workspace. For the conformance test and the feed's tests.
 */
final class FakeRewardsDataset implements Dataset
{
    /** @var array<int, list<array<string, mixed>>> rows by workspace */
    public array $rows = [];

    public function __construct(private readonly string $permission = 'loyalty_plus:read')
    {
    }

    public function name(): string
    {
        return 'Rewards';
    }

    public function label(): array
    {
        return ['en' => 'Rewards handed over', 'ar' => 'المكافآت المسلّمة'];
    }

    public function permission(): string
    {
        return $this->permission;
    }

    public function fields(): array
    {
        return [
            Field::string('reward_name', ['en' => 'Reward', 'ar' => 'المكافأة'], true),
            Field::int('contact_id', ['en' => 'Customer', 'ar' => 'العميل'], true),
            Field::decimal('value', ['en' => 'Value', 'ar' => 'القيمة']),
            Field::string('currency', ['en' => 'Currency', 'ar' => 'العملة']),
            Field::dateTime('handed_at', ['en' => 'Handed over', 'ar' => 'وقت التسليم'], true),
        ];
    }

    /** Adds a live row to a workspace and returns its id. */
    public function add(int $workspaceId, string $reward, string $updatedAt, string $value = '1.500'): int
    {
        $id = 1 + count($this->rows, COUNT_RECURSIVE);
        $this->rows[$workspaceId][] = [
            'id' => $id,
            'updated_at' => $updatedAt,
            'deleted' => false,
            'reward_name' => $reward,
            'contact_id' => 41,
            'value' => $value,
            'currency' => 'JOD',
            'handed_at' => $updatedAt,
        ];

        return $id;
    }

    public function rows(Request $request): array
    {
        $rows = array_values(array_filter($this->rows[$request->workspaceId] ?? [], [$request, 'wants']));
        usort($rows, static fn (array $a, array $b): int => $request->byChange
            ? [$a['updated_at'], $a['id']] <=> [$b['updated_at'], $b['id']]
            : $a['id'] <=> $b['id']);

        return array_slice($rows, 0, $request->limit);
    }

    public function count(Request $request): int
    {
        $all = new Request($request->workspaceId, $request->profileId, $request->conditions);

        return count(array_filter($this->rows[$request->workspaceId] ?? [], [$all, 'wants']));
    }
}
