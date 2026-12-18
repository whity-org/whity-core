<?php

declare(strict_types=1);

namespace Whity\Core\Ai;

/**
 * Runs the local runner's program (WHIT-1631). Tests pass a script; in
 * production it is {@see ProcLocalProcess}.
 */
interface LocalProcess
{
    /**
     * @param list<string> $command the program and its arguments, never through a shell
     * @return array{exit: int, stdout: string}
     *
     * @throws AiHttpFailure When it could not start or ran out of time.
     */
    public function run(array $command, string $stdin, int $timeoutSeconds): array;
}
