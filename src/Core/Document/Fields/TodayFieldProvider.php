<?php

declare(strict_types=1);

namespace Whity\Core\Document\Fields;

/**
 * The Today group every template has: the date the document is made. In a PDF
 * it is the date Whity Render made it, frozen with the other values (E.16).
 */
final class TodayFieldProvider implements DocumentFieldProvider
{
    private FieldLabels $labels;

    /** @var \Closure(): \DateTimeImmutable */
    private \Closure $now;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $now For tests.
     */
    public function __construct(?FieldLabels $labels = null, ?\Closure $now = null)
    {
        $this->labels = $labels ?? new FieldLabels();
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    /** Where the day is kept in each paper language, beside `today`. Not fields a template can use. */
    public const IN_LANGUAGE = ['en' => 'today_en', 'ar' => 'today_ar'];

    /**
     * The day as a paper in this language prints it, at its top (WHIT-1854) and
     * in its text (WHIT-1855). A document issued before this was kept has only `today`, and keeps it.
     *
     * @param array<string, ?string> $values
     */
    public static function onPaper(array $values, string $paper): ?string
    {
        return $values[self::IN_LANGUAGE[$paper === 'ar' ? 'ar' : 'en']] ?? $values['today'] ?? null;
    }

    /**
     * These values with the Today field as a paper in this language prints it.
     *
     * @param array<string, ?string> $values
     * @return array<string, ?string>
     */
    public static function valuesOnPaper(array $values, string $paper): array
    {
        return isset($values['today']) ? ['today' => self::onPaper($values, $paper)] + $values : $values;
    }

    /**
     * Was this document issued before the day was kept in each language? It
     * prints again with the words and the date it was issued with (WHIT-1855).
     *
     * @param array<string, ?string> $values
     */
    public static function issuedBefore(array $values): bool
    {
        return isset($values['today']) && array_intersect_key($values, array_flip(self::IN_LANGUAGE)) === [];
    }

    public function recordType(): string
    {
        return '*';
    }

    public function recordLabel(): string
    {
        return $this->labels->get('fields.group.today', 'Today');
    }

    public function groups(int $tenantId): array
    {
        return [[
            'group' => $this->recordLabel(),
            'items' => [['path' => 'today', 'label' => $this->labels->get('fields.today', 'Today'), 'sample' => $this->today($tenantId)]],
        ]];
    }

    public function values(int $tenantId, int $callerId, callable $hasPermission, ?string $recordId): array
    {
        $now = ($this->now)();
        $values = ['today' => $this->labels->date($now, $tenantId)];
        foreach (self::IN_LANGUAGE as $paper => $path) {
            $values[$path] = $this->labels->dateIn($paper, $now, $tenantId);
        }

        return ['label' => '', 'values' => $values];
    }

    public function records(int $tenantId, int $callerId, callable $hasPermission, string $query, int $limit): array
    {
        return [];
    }

    private function today(int $tenantId): string
    {
        return $this->labels->date(($this->now)(), $tenantId);
    }
}
