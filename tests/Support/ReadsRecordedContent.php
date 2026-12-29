<?php

declare(strict_types=1);

namespace Tests\Support;

use Whity\Core\Document\Routing\RouteContentSheet;
use Whity\Core\Document\Routing\RouteSubjectContentInterface;
use Whity\Core\Document\Routing\RouteSubjectProviderInterface;

/** What the approval page says of a recorded version (WHIT-2039). */
trait ReadsRecordedContent
{
    /**
     * The recorded fields the page says nothing about: each one is swapped for
     * something that can't be written, and the page must then read differently.
     * A field added to a snapshot turns up here until it is shown or named.
     *
     * @return list<string> a field of the lines as `lines.name`
     */
    private static function leftOutOf(RouteSubjectProviderInterface&RouteSubjectContentInterface $subject, int $tenantId, int $subjectId): array
    {
        $recorded = $subject->snapshot($tenantId, $subjectId);
        self::assertIsArray($recorded);
        $read = static function (array $data) use ($subject, $tenantId): ?array {
            /** @var array<string, mixed> $data */
            $sheet = new RouteContentSheet();
            $subject->describe($tenantId, $data, $sheet);

            return $sheet->present();
        };
        $asRecorded = $read($recorded);
        self::assertNotNull($asRecorded);
        self::assertSame([], $asRecorded['unshown'], 'everything recorded here can be written');

        $left = [];
        foreach (array_keys($recorded) as $field) {
            if ($read([$field => ['?']] + $recorded) === $asRecorded) {
                $left[] = $field;
            }
        }
        $lines = $recorded['lines'] ?? null;
        if (is_array($lines)) {
            self::assertIsArray($lines[0] ?? null, 'a line to read');
            foreach (array_keys($lines[0]) as $field) {
                $changed = array_map(static fn (mixed $line): array => [$field => ['?']] + (is_array($line) ? $line : []), $lines);
                if ($read(['lines' => $changed] + $recorded) === $asRecorded) {
                    $left[] = 'lines.' . $field;
                }
            }
        }

        return $left;
    }
}
