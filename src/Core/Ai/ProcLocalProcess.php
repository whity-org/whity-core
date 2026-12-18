<?php

declare(strict_types=1);

namespace Whity\Core\Ai;

/**
 * The local runner's program as a child process (WHIT-1631): no shell, the
 * prompt on stdin, stdout kept up to 2 MB, stderr thrown away (it may echo the
 * program's own settings), killed when its time is up.
 */
final class ProcLocalProcess implements LocalProcess
{
    private const MAX_OUTPUT = 2_097_152;

    public function run(array $command, string $stdin, int $timeoutSeconds): array
    {
        $pipes = [];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes);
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
