<?php

declare(strict_types=1);

namespace Whity\Cli\Commands;

/**
 * Plugins management command
 */
class PluginsCommand extends BaseCommand implements CliCommand
{
    /**
     * The help this command already wrote, routed through the interface.
     *
     * `showHelp()` used to be reached as an ACTION — `PluginsCommand --help` matched it
     * in the first position. That is why `PluginsCommand <action> --help` ran the
     * action instead: the flag was never in the position that matched. The runner
     * now intercepts it anywhere, so this is how the text still gets printed.
     */
    public function printHelp(string $commandName): bool
    {
        $this->showHelp();

        return true;
    }

    /** @return list<string>|null */
    public function knownFlags(): ?array
    {
        // Not declared yet: this command has not been audited for the full set
        // of options it accepts, and null means "do not validate" rather than
        // "accepts nothing". Declaring an incomplete list here would reject
        // flags that currently work.
        return null;
    }

    /**
     * Execute the command
     *
     * @param array $argv Command arguments
     * @return int Exit code
     */
    public function execute(array $argv): int
    {
        $action = array_shift($argv) ?: 'list';

        return match ($action) {
            'list' => $this->list(),
            'enable' => $this->enable($argv),
            'disable' => $this->disable($argv),
            'reload' => $this->reload(),
            'uninstall' => $this->uninstall($argv),
            'agent-context' => $this->agentContext($argv),
            'role-approve' => $this->roleApprove($argv),
            'core-grants' => $this->coreGrants($argv),
            'core-grant-approve' => $this->coreGrantChange($argv, true),
            'core-grant-revoke' => $this->coreGrantChange($argv, false),
            'validate' => $this->validate($argv),
            '--help', '-h', 'help' => $this->showHelp(),
            default => $this->unknownAction($action),
        };
    }

    /**
     * List plugins
     */
    private function list(): int
    {
        $response = $this->callApi('GET', '/api/plugins');

        if ($response->getStatusCode() !== 200) {
            // Fallback: If endpoint doesn't exist yet, we might want to implement it or use local logic
            // But let's try to follow the "wrapper around endpoints" instruction.
            echo "Error: " . $response->getBody() . "\n";
            return 1;
        }

        $data = json_decode($response->getBody(), true);
        $plugins = $data['data'] ?? [];

        $headers = ['ID', 'Name', 'Status', 'Route', 'Method'];
        $rows = array_map(function ($plugin) {
            return [
                $plugin['id'],
                $plugin['name'],
                $plugin['enabled'] ? 'Enabled' : 'Disabled',
                $plugin['route'] ?? '-',
                $plugin['method'] ?? '-',
            ];
        }, $plugins);

        $this->renderTable($headers, $rows);
        return 0;
    }

    /**
     * Enable a plugin
     */
    private function enable(array $argv): int
    {
        if (empty($argv)) {
            echo "Error: Missing plugin ID.\n";
            $this->showHelp();
            return 1;
        }

        $id = array_shift($argv);

        $response = $this->callApi('POST', "/api/plugins/{$id}/enable");

        if ($response->getStatusCode() === 200) {
            echo "Plugin '{$id}' enabled successfully.\n";
            return 0;
        }

        echo "Error: " . $response->getBody() . "\n";
        return 1;
    }

    /**
     * Disable a plugin
     */
    private function disable(array $argv): int
    {
        if (empty($argv)) {
            echo "Error: Missing plugin ID.\n";
            $this->showHelp();
            return 1;
        }

        $id = array_shift($argv);

        $response = $this->callApi('POST', "/api/plugins/{$id}/disable");

        if ($response->getStatusCode() === 200) {
            echo "Plugin '{$id}' disabled successfully.\n";
            $payload = json_decode($response->getBody(), true);
            $this->showWarning(is_array($payload) && is_array($payload['data'] ?? null) ? $payload['data'] : []);
            return 0;
        }

        echo "Error: " . $response->getBody() . "\n";
        return 1;
    }

    /**
     * Reload plugins
     */
    private function reload(): int
    {
        // This might be a special operation, or just list again
        echo "Reloading plugins...\n";
        $response = $this->callApi('POST', '/api/plugins/reload');

        if ($response->getStatusCode() === 200) {
            echo "Plugins reloaded successfully.\n";
            return 0;
        }

        echo "Error: " . $response->getBody() . "\n";
        return 1;
    }

    /**
     * Uninstall a plugin (disable + rollback migrations + remove directory).
     *
     * Flags:
     *   --dry-run  Print what would happen without mutating anything.
     *   --now      Delete its data at once instead of after 30 days. Says what goes, and asks for the
     *              plugin's name to be typed.
     *   --confirm=<name>  The same answer, for a script.
     *   --force    With --now it no longer drops the code of a plugin whose clean-up failed.
     *
     * @param array<int, string> $argv
     */
    private function uninstall(array $argv): int
    {
        $id = null;
        $dryRun = false;
        $force = false;
        $now = false;
        $confirm = null;

        foreach ($argv as $arg) {
            if (str_starts_with($arg, '--confirm=')) {
                $confirm = substr($arg, strlen('--confirm='));
            } elseif ($arg === '--dry-run') {
                $dryRun = true;
            } elseif ($arg === '--now') {
                $now = true;
            } elseif ($arg === '--force') {
                $force = true;
            } elseif ($id === null && !str_starts_with($arg, '--')) {
                $id = $arg;
            }
        }

        if ($id === null || $id === '') {
            echo "Error: Missing plugin ID.\n";
            $this->showHelp();
            return 1;
        }

        $body = ['dry_run' => $dryRun, 'force' => $force, 'now' => $now];
        if ($now && $confirm !== null) {
            $body['confirm'] = $confirm;
        }
        $response = $this->callApi('POST', "/api/plugins/{$id}/uninstall", $body);
        $asked = $response->getStatusCode() === 422 ? (json_decode($response->getBody(), true)['details'] ?? null) : null;
        if (is_array($asked) && ($asked['reason'] ?? null) === 'confirm_name') {
            $name = (string) $asked['plugin'];
            $this->sayWhatGoes($name, (array) $asked['deletes']);
            $answer = $confirm === null ? $this->answer("Type {$name} to delete it: ") : $confirm;
            if ($answer !== $name) {
                echo $answer === null
                    ? "Nothing was removed. To go on, add --confirm={$name}\n"
                    : "That is not its name. Nothing was removed.\n";
                return 1;
            }
            $response = $this->callApi('POST', "/api/plugins/{$id}/uninstall", ['confirm' => $name] + $body);
        }
        $statusCode = $response->getStatusCode();
        $payload = json_decode($response->getBody(), true);
        $data = is_array($payload) && isset($payload['data']) && is_array($payload['data'])
            ? $payload['data']
            : [];

        if ($dryRun) {
            echo "Dry-run plan for uninstalling plugin '{$id}':\n\n";

            $migrations = (array) ($data['migrations_to_roll_back'] ?? []);
            $migrationsLabel = empty($migrations) ? '(none)' : implode(', ', $migrations);
            $willRemove = ($data['will_remove_directory'] ?? false) ? 'yes' : 'no';

            $this->renderTable(
                ['Field', 'Value'],
                [
                    ['Plugin', (string) ($data['plugin'] ?? $id)],
                    ['Status', (string) ($data['status'] ?? '-')],
                    ['Migrations to roll back', $migrationsLabel],
                    ['Directory', (string) ($data['directory'] ?? '(unknown)')],
                    ['Will remove directory', $willRemove],
                ]
            );

            return 0;
        }

        if ($statusCode !== 200) {
            $errors = (array) ($data['errors'] ?? []);
            echo "Error uninstalling plugin '{$id}':\n";
            foreach ($errors as $err) {
                echo "  - {$err}\n";
            }
            if ($errors === []) {
                echo $response->getBody() . "\n";
            }
            return 1;
        }

        if ($now && isset($data['files'])) {
            echo "Plugin '{$id}' uninstalled, and its data is deleted.\n";
            echo "  Files deleted    : {$data['files']}\n";
            echo "  Secrets deleted  : {$data['secrets']}\n";
            $this->sayWhatStays((array) ($data['left'] ?? []));

            return 0;
        }

        $rolled = count((array) ($data['migrations_rolled_back'] ?? []));
        $removed = ($data['directory_removed'] ?? false) ? 'yes' : 'no';

        echo "Plugin '{$id}' uninstalled successfully.\n";
        echo "  Migrations rolled back : {$rolled}\n";
        echo "  Directory removed      : {$removed}\n";
        $this->showWarning($data);

        return 0;
    }

    /** @param array<mixed> $data */
    private function showWarning(array $data): void
    {
        if (is_string($data['warning'] ?? null)) {
            echo "Warning: {$data['warning']}\n";
        }
    }

    /**
     * Which code plugins' MCP prompts and resources may reach AI agents (SDK 1.80,
     * WHIT-993). An operator action: it runs on the server, against the
     * deployment's own database, and every grant and revoke is audited. A revoke
     * applies to the next call; a new grant once workers reload their plugins
     * (`plugin reload`) or restart.
     *
     * @param array<mixed> $argv
     */
    private function agentContext(array $argv): int
    {
        $action = array_shift($argv);
        $action = is_string($action) ? $action : 'list';
        $pdo    = \Whity\Database\Database::connect()->getPdo();
        $grants = new \Whity\Core\Plugin\Trust\AgentContextGrants(
            $pdo,
            new \Whity\Core\Plugin\Trust\CodePluginVerification($pdo, new \Whity\Core\Plugin\Store\StoreMarks(
                new \Whity\Core\Settings\GlobalSettingsRepository($pdo),
                new \Whity\Core\Plugin\PluginRecords($pdo),
                static fn (string $url): ?array => (new \Whity\Core\Http\HttpFetcher(timeoutSeconds: 10))->getJson($url),
            )),
            new \Whity\Core\Audit\AuditLogger($pdo),
        );
        if ($action === 'list') {
            $rows = array_map(static fn (array $g): array => [$g['plugin'], $g['grantedAt']], $grants->list());
            if ($rows === []) {
                echo "No plugin may put prompts or resources in front of AI agents.\n";
                return 0;
            }
            $this->renderTable(['Plugin', 'Granted at'], $rows);
            return 0;
        }
        $name = array_shift($argv);
        if (!in_array($action, ['grant', 'revoke'], true) || !is_string($name) || $name === '') {
            echo "Usage: whity-cli plugin agent-context [list | grant <name> | revoke <name>]\n";
            return 1;
        }
        if ($action === 'grant') {
            try {
                $granted = $grants->grant($name, null);
            } catch (\Whity\Core\Plugin\Trust\NotVerifiedException $e) {
                echo 'Refused: ' . $e->getMessage() . ".\n";
                return 1;
            }
            echo $granted
                ? "Granted: {$name}'s MCP prompts and resources can reach AI agents once workers reload plugins.\n"
                : "{$name} was already granted.\n";
            return 0;
        }
        echo $grants->revoke($name, null) ? "Revoked: {$name}'s prompts and resources no longer reach AI agents.\n" : "{$name} was not granted.\n";
        return 0;
    }

    /**
     * Let a plugin grant its own permissions to an existing role it did not
     * create (#1907). Roles a plugin made before 0.2.26 (migration 221) carry
     * no creator, so the seeder refuses them until the operator approves each
     * one. Goes through the app's API: operator only, audited.
     *
     * Usage: plugin role-approve <plugin> <role> [--tenant <workspace id>]
     *
     * @param array<mixed> $argv
     */
    private function roleApprove(array $argv): int
    {
        $positional = [];
        $tenantId = null;
        for ($i = 0; $i < count($argv); $i++) {
            $arg = $argv[$i];
            if (!is_string($arg)) {
                continue;
            }
            if ($arg === '--tenant' || str_starts_with($arg, '--tenant=')) {
                $value = $arg === '--tenant' ? ($argv[++$i] ?? '') : substr($arg, strlen('--tenant='));
                if (!is_string($value) || !ctype_digit($value)) {
                    echo "Error: --tenant needs a workspace id.\n";
                    return 1;
                }
                $tenantId = (int) $value;
                continue;
            }
            $positional[] = $arg;
        }

        if (count($positional) !== 2 || $positional[0] === '' || $positional[1] === '') {
            echo "Usage: whity-cli plugin role-approve <plugin> <role> [--tenant <workspace id>]\n";
            return 1;
        }
        [$plugin, $role] = $positional;

        $response = $this->callApi(
            'POST',
            '/api/plugins/' . rawurlencode($plugin) . '/roles/' . rawurlencode($role) . '/approve',
            $tenantId === null ? [] : ['tenant_id' => $tenantId]
        );

        if ($response->getStatusCode() !== 200) {
            echo "Error: " . $response->getBody() . "\n";
            return 1;
        }

        $payload = json_decode($response->getBody(), true);
        $already = is_array($payload) && is_array($payload['data'] ?? null) && ($payload['data']['already_allowed'] ?? false) === true;
        echo $already
            ? "{$plugin} could already grant its permissions to role {$role}.\n"
            : "Approved: {$plugin} can now grant its own permissions to role {$role}. They were granted.\n";

        return 0;
    }

    /**
     * #2256: what core permissions the plugin asks for its roles, and what is
     * approved, per workspace.
     *
     * Usage: plugin core-grants <plugin> [--tenant <workspace id>]
     *
     * @param array<mixed> $argv
     */
    private function coreGrants(array $argv): int
    {
        [$positional, $tenantId, $error] = self::positionalAndTenant($argv);
        if ($error !== null || count($positional) !== 1) {
            echo $error ?? "Usage: whity-cli plugin core-grants <plugin> [--tenant <workspace id>]\n";
            return 1;
        }

        $path = '/api/plugins/' . rawurlencode($positional[0]) . '/core-grants'
            . ($tenantId === null ? '' : '?tenant_id=' . $tenantId);
        $response = $this->callApi('GET', $path);
        if ($response->getStatusCode() !== 200) {
            echo "Error: " . $response->getBody() . "\n";
            return 1;
        }

        $payload = json_decode($response->getBody(), true);
        $data = is_array($payload) && is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $requests = is_array($data['requests'] ?? null) ? $data['requests'] : [];
        if ($requests === [] && ($data['grants'] ?? []) === []) {
            echo "{$positional[0]} asks for no core permissions.\n";
            return 0;
        }

        $rows = [];
        foreach (is_array($data['grants'] ?? null) ? $data['grants'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $requested = is_array($row['requested'] ?? null) ? $row['requested'] : [];
            $granted = is_array($row['granted'] ?? null) ? $row['granted'] : [];
            $tenant = (int) ($row['tenant_id'] ?? 0);
            $rows[] = [
                $tenant === 0 ? 'global roles' : $tenant . ' ' . (string) ($row['workspace'] ?? ''),
                (string) ($row['role'] ?? ''),
                implode(', ', array_map('strval', $requested)),
                $granted === [] ? '-' : implode(', ', array_map('strval', $granted)),
            ];
        }
        $this->renderTable(['Workspace', 'Role', 'Asks for', 'Approved'], $rows);
        echo "\nApprove with: whity-cli plugin core-grant-approve {$positional[0]} <role> --tenant <workspace id>\n";

        return 0;
    }

    /**
     * #2256: approve or revoke the core permissions a plugin asks for one role.
     *
     * Usage: plugin core-grant-approve|core-grant-revoke <plugin> <role> (--tenant <workspace id> | --all-workspaces)
     *
     * WHIT-1592: `--tenant` approves in that workspace only, also a plugin's
     * global role. Every workspace only with `--all-workspaces`, never by
     * default.
     *
     * @param array<mixed> $argv
     */
    private function coreGrantChange(array $argv, bool $approve): int
    {
        $verb = $approve ? 'core-grant-approve' : 'core-grant-revoke';
        $all = in_array('--all-workspaces', $argv, true);
        [$positional, $tenantId, $error] = self::positionalAndTenant(
            array_values(array_filter($argv, static fn (mixed $a): bool => $a !== '--all-workspaces'))
        );
        $usage = "Usage: whity-cli plugin {$verb} <plugin> <role> (--tenant <workspace id> | --all-workspaces)\n";
        if ($error !== null || count($positional) !== 2 || $positional[0] === '' || $positional[1] === '') {
            echo $error ?? $usage;
            return 1;
        }
        if ($all === ($tenantId !== null)) {
            echo "Error: give --tenant <workspace id>, or --all-workspaces for every workspace.\n" . $usage;
            return 1;
        }
        [$plugin, $role] = $positional;

        $body = ['tenant_id' => $all ? 0 : $tenantId];
        if ($approve) {
            // The API approves only what it is told, so ask what the plugin asks for now; the answer prints it.
            $listed = json_decode($this->callApi('GET', '/api/plugins/' . rawurlencode($plugin) . '/core-grants')->getBody(), true);
            $asked = is_array($listed) ? ($listed['data']['requests'][$role] ?? null) : null;
            $body['permissions'] = is_array($asked) ? $asked : [];
        }

        $response = $this->callApi(
            'POST',
            '/api/plugins/' . rawurlencode($plugin) . '/core-grants/' . rawurlencode($role) . ($approve ? '/approve' : '/revoke'),
            $body
        );
        if ($response->getStatusCode() !== 200) {
            echo "Error: " . $response->getBody() . "\n";
            return 1;
        }

        $payload = json_decode($response->getBody(), true);
        $data = is_array($payload) && is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $key = $approve ? 'approved' : 'revoked';
        $changed = is_array($data[$key] ?? null) ? $data[$key] : [];
        if ($changed === []) {
            echo $approve
                ? "Nothing new to approve: role {$role} already has what {$plugin} asks for.\n"
                : "Nothing to revoke for role {$role}.\n";
            return 0;
        }
        echo ($approve ? 'Approved' : 'Revoked') . " for role {$role}: " . implode(', ', array_map('strval', $changed)) . "\n";

        return 0;
    }

    /**
     * Split arguments into positionals and an optional `--tenant <id>`.
     *
     * @param array<mixed> $argv
     * @return array{0: list<string>, 1: int|null, 2: string|null}
     */
    private static function positionalAndTenant(array $argv): array
    {
        $positional = [];
        $tenantId = null;
        for ($i = 0; $i < count($argv); $i++) {
            $arg = $argv[$i];
            if (!is_string($arg)) {
                continue;
            }
            if ($arg === '--tenant' || str_starts_with($arg, '--tenant=')) {
                $value = $arg === '--tenant' ? ($argv[++$i] ?? '') : substr($arg, strlen('--tenant='));
                if (!is_string($value) || !ctype_digit($value)) {
                    return [[], null, "Error: --tenant needs a workspace id.\n"];
                }
                $tenantId = (int) $value;
                continue;
            }
            $positional[] = $arg;
        }

        return [$positional, $tenantId, null];
    }

    /**
     * Check a plugin's plugin.json before it is installed (SDK 1.163, D4).
     * Offline: no database and no running Whity.
     *
     * @param array<mixed> $argv
     */
    private function validate(array $argv): int
    {
        $json = in_array('--json', $argv, true);
        $paths = array_values(array_filter($argv, static fn (mixed $a): bool => is_string($a) && !str_starts_with($a, '--')));
        $path = is_string($paths[0] ?? null) ? $paths[0] : '.';

        $result = \Whity\Core\Plugin\PluginManifestCheck::run($path);
        if ($json) {
            echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

            return $result['ok'] ? 0 : 1;
        }
        if ($result['ok']) {
            echo "{$result['file']} is valid: {$result['name']} {$result['version']}.\n";

            return 0;
        }
        echo "{$result['file']} has " . count($result['errors']) . " problem(s):\n";
        foreach ($result['errors'] as $error) {
            echo "  - {$error}\n";
        }

        return 1;
    }

    /**
     * Show help for plugins command
     */
    private function showHelp(): int
    {
        echo "Usage: whity-cli plugin <action> [arguments]\n\n";
        echo "Actions:\n";
        echo "  list                                  List all plugins\n";
        echo "  enable <id>                           Enable a plugin\n";
        echo "  disable <id>                          Disable a plugin\n";
        echo "  reload                                Reload discovered plugins\n";
        echo "  uninstall <id> [--dry-run]            Uninstall a plugin; its data is kept for 30 days\n";
        echo "  uninstall <id> --now [--confirm=<name>]  Delete its data at once; says what goes and asks for its name\n";
        echo "                                        (--force no longer drops the code of a plugin whose clean-up failed: it stays, so you can try again)\n";
        echo "  agent-context [list]                  Plugins whose MCP prompts and resources may reach AI agents\n";
        echo "  agent-context grant <name>            Let this Verified plugin's prompts and resources reach AI agents\n";
        echo "  agent-context revoke <name>           Stop them, at once\n";
        echo "  role-approve <plugin> <role> [--tenant <id>]  Let a plugin grant its own permissions to an existing role\n";
        echo "  core-grants <plugin> [--tenant <id>]  Core permissions the plugin asks for its roles, and what is approved\n";
        echo "  core-grant-approve <plugin> <role> --tenant <id>|--all-workspaces  Grant a role the core permissions the plugin asks for it\n";
        echo "  core-grant-revoke <plugin> <role> --tenant <id>|--all-workspaces  Take them back\n";
        echo "  validate [<dir or plugin.json>] [--json]  Check a plugin's plugin.json before installing it (offline)\n";
        return 0;
    }

    /** @param array<string, mixed> $deletes */
    private function sayWhatGoes(string $name, array $deletes): void
    {
        $tables = array_map(strval(...), (array) ($deletes['tables'] ?? []));
        echo "This deletes '{$name}' and its data for good, in every workspace. It can't be reinstalled with its data.\n";
        if (isset($deletes['workspaces'])) {
            $count = (int) $deletes['workspaces'];
            echo '  ' . match (true) {
                $count === 0 => 'No workspace uses it.',
                $count === 1 => '1 workspace uses it. Its admins get a notice in their Inbox.',
                $count > 2 && ($deletes['all'] ?? false) === true => "It is on for all {$count} workspaces. Their admins get a notice in their Inbox.",
                default => "{$count} workspaces use it. Their admins get a notice in their Inbox.",
            } . "\n";
        }
        echo '  Its code     : yes' . "\n";
        echo '  Tables       : ' . match (true) {
            ($deletes['tables_stay'] ?? false) === true => 'its code does not load, so its tables stay',
            $tables === [] => 'whatever its own clean-up removes (it lists none)',
            default => count($tables) . ' (' . implode(', ', $tables) . ')',
        } . "\n";
        echo '  Files        : about ' . (int) ($deletes['files'] ?? 0) . "\n";
        echo '  Secrets      : about ' . (int) ($deletes['secrets'] ?? 0) . "\n";
        echo "  Counted now. What people add before you answer is deleted too.\n";
        $this->sayWhatStays((array) ($deletes['left'] ?? []));
        echo "Without --now it is kept for 30 days first.\n";
    }

    /** @param array<int|string, mixed> $left */
    private function sayWhatStays(array $left): void
    {
        foreach ($left as $workspace => $counts) {
            $counts = (array) $counts;
            echo "  Stays in workspace {$workspace}, where the same name is used by something else: "
                . (int) ($counts['files'] ?? 0) . ' files, ' . (int) ($counts['secrets'] ?? 0) . " secrets\n";
        }
    }

    /** What the person types, or null when nobody is there to type. */
    protected function answer(string $question): ?string
    {
        if (!stream_isatty(STDIN)) {
            return null;
        }
        echo $question;
        $line = fgets(STDIN);

        return $line === false ? null : trim($line);
    }

    /**
     * Handle unknown action
     */
    private function unknownAction(string $action): int
    {
        echo "Unknown plugin action: {$action}\n";
        $this->showHelp();
        return 1;
    }
}
