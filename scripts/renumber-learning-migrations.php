<?php

declare(strict_types=1);

/**
 * Moves learning's eight migrations (WHIT-1662) to a new first number, while
 * the pull request waits for its final numbers. The number lives only in
 * the file names and in CoreTables and TenantOwnedTables, so those are all
 * it changes. Run from the repository root:
 *
 *   php scripts/renumber-learning-migrations.php 497
 *
 * A database that already ran the old numbers is made new, never renamed.
 * Delete this script once the numbers are final.
 */

$names = [
    'create_learn_courses', 'create_learn_items', 'create_learn_item_links', 'create_learn_enrolments',
    'create_learn_sessions', 'create_learn_item_state', 'grant_learning_permissions', 'create_learn_sync_removals',
];
$first = (int) ($argv[1] ?? 0);
if ($first < 1) {
    fwrite(STDERR, "Give the new first number, such as 497.\n");
    exit(2);
}
$dir = 'database/migrations';
$moves = [];
foreach ($names as $i => $name) {
    $found = glob("{$dir}/[0-9][0-9][0-9]_{$name}.php") ?: [];
    if (count($found) !== 1) {
        fwrite(STDERR, "Expected one file for {$name}, found " . count($found) . "\n");
        exit(1);
    }
    $old = basename($found[0]);
    $new = sprintf('%03d_%s.php', $first + $i, $name);
    $moves[$old] = $new;
}
foreach ($moves as $old => $new) {
    if ($old !== $new && is_file("{$dir}/{$new}")) {
        fwrite(STDERR, "{$new} already exists: another change holds that number.\n");
        exit(1);
    }
}
// Two passes through temporary names, so overlapping ranges never collide.
foreach ($moves as $old => $new) {
    rename("{$dir}/{$old}", "{$dir}/{$old}.moving");
}
foreach ($moves as $old => $new) {
    rename("{$dir}/{$old}.moving", "{$dir}/{$new}");
}
foreach (['src/Core/Tenant/CoreTables.php', 'src/Core/Tenant/TenantOwnedTables.php'] as $file) {
    $text = (string) file_get_contents($file);
    $text = preg_replace_callback(
        "/'([0-9]{3})_(" . implode('|', $names) . ")\.php'/",
        static fn (array $m): string => "'" . $moves[$m[1] . '_' . $m[2] . '.php'] . "'",
        $text,
    );
    file_put_contents($file, $text);
}
foreach ($moves as $old => $new) {
    echo "{$old} -> {$new}\n";
}
