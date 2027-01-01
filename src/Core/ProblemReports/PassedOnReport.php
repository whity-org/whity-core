<?php

declare(strict_types=1);

namespace Whity\Core\ProblemReports;

/**
 * What the platform administrators read of a report an admin passed on to them
 * (WHIT-2180).
 *
 * The admin's preview and the platform administrators' own read both come from
 * {@see self::of()}, so what is shown before passing on is what is read after.
 * Every field is named here: a column added to reports later stays out until
 * somebody adds it. The person's name, email and id, whether they were signed
 * in, and the answers never go.
 */
final class PassedOnReport
{
    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $report a row of {@see ProblemReports}
     * @param array{profile_id: ?int, name: string} $by the admin
     * @return array<string, mixed>
     */
    public static function of(array $report, bool $withPicture, string $workspace, array $by, string $at): array
    {
        return [
            'number' => $report['number'],
            'words' => $report['words'],
            'picture' => $withPicture && $report['picture_file_id'] !== null,
            'passed_on' => ['workspace' => $workspace, 'by' => $by['name'], 'at' => $at],
        ] + self::facts($report);
    }

    /**
     * The page, the device and the last steps; the workspace's admins read the same.
     *
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    public static function facts(array $report): array
    {
        return [
            'page' => $report['page'],
            'doing' => $report['doing'],
            'steps' => $report['steps'],
            'language' => $report['language'],
            'browser' => $report['browser'],
            'device' => $report['device'],
            'screen' => $report['screen_width'] === null ? null : ['width' => $report['screen_width'], 'height' => $report['screen_height']],
            'version' => $report['app_version'],
            'sent_at' => $report['created_at'],
        ];
    }
}
