<?php

declare(strict_types=1);

namespace Whity\Core\Ai;

/**
 * The local runner's program as a child process (WHIT-1631): no shell, the
 * prompt on stdin, stdout kept up to 2 MB, stderr thrown away (it may echo the
 * program's own settings), killed when its time is up.
 *
 * It starts in an empty folder and sees only the variables such a program
 * needs (WHIT-2081): the server's own settings are not its business.
 */
final class ProcLocalProcess implements LocalProcess
{
    private const MAX_OUTPUT = 2_097_152;

    /** What a program needs to start, reach the internet, and sign in its own way. */
    private const VARIABLES = '/^(PATH|PATHEXT|HOME|USER|LOGNAME|SHELL|LANG|LC_\w+|TZ|TMPDIR|TEMP|TMP|XDG_\w+|SYSTEMROOT|WINDIR|COMSPEC|USERPROFILE|APPDATA|LOCALAPPDATA'
        . '|HTTPS?_PROXY|NO_PROXY|ALL_PROXY|SSL_CERT_\w+|NODE_EXTRA_CA_CERTS|(ANTHROPIC|CLAUDE|CODEX|OPENAI|OLLAMA)_\w+)$/i';

    public function run(array $command, string $stdin, int $timeoutSeconds): array
    {
        $folder = sys_get_temp_dir() . '/whity-local-runner';
        if (!is_dir($folder) && !@mkdir($folder, 0700) && !is_dir($folder)) {
            throw new AiHttpFailure('The local runner could not start.');
        }
        $pipes = [];
        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']],
            $pipes,
            $folder,
            array_filter(getenv(), static fn (string $name): bool => preg_match(self::VARIABLES, $name) === 1, ARRAY_FILTER_USE_KEY),
        );
        if (!is_resource($process)) {
            throw new AiHttpFailure('The local runner could not start.');
        }
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        $out = '';
        $deadline = microtime(true) + max(1, $timeoutSeconds);
        while (true) {
            $read = [$pipes[1]];
            $write = null;
            $except = null;
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                proc_close($process);
                throw new AiHttpFailure('The local runner took too long.', true);
            }
            if (stream_select($read, $write, $except, (int) floor($left), (int) (($left - floor($left)) * 1_000_000)) === false) {
                break;
            }
            $piece = fread($pipes[1], 65536);
            if ($piece !== false && $piece !== '') {
                $out .= $piece;
                if (strlen($out) > self::MAX_OUTPUT) {
                    proc_terminate($process, 9);
                    break;
                }
            }
            if (feof($pipes[1])) {
                break;
            }
        }
        fclose($pipes[1]);
        $exit = proc_close($process);

        return ['exit' => $exit, 'stdout' => $out];
    }
}
