<?php

declare(strict_types=1);

namespace Whity\Core\Splash;

/** What was asked can't be done; `fields` says which values to fix, when it is about values. */
final class SplashRefused extends \RuntimeException
{
    /** @param array<string, string> $fields field => what to do, such as `texts.en.heading` */
    public function __construct(public readonly string $clientMessage, public readonly int $status = 422, public readonly array $fields = [])
    {
        parent::__construct($clientMessage);
    }

    public static function notFound(): self
    {
        return new self('There is no such splash screen here.', 404);
    }
}
