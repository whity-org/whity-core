<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use InvalidArgumentException;

/**
 * What is wrong with how a step is set up, with a fixed code and the numbers its
 * words need, so a screen can say it in the reader's language (#3480).
 *
 * The message stays what it was: the sentence for whoever calls the API.
 */
final class RouteStepRefused extends InvalidArgumentException
{
    /** Who the step goes to is not chosen, or can't be used. */
    public const CHOOSE_WHO = 'choose_who';

    /** @param array<string, string|int> $details the code first */
    private function __construct(string $message, private readonly array $details)
    {
        parent::__construct($message);
    }

    /** @param array<string, string|int> $details the numbers its words need */
    public static function because(string $message, string $code, array $details = []): self
    {
        return new self($message, ['code' => $code] + $details);
    }

    /** @return array<string, string|int> the code, and what its words need */
    public function details(): array
    {
        return $this->details;
    }

    /**
     * The details of a refusal at `$step`; empty when it has no code, as one
     * from a plugin's own rule has none: only the plugin knows its words.
     *
     * @return array<string, string|int>
     */
    public static function detailsOf(InvalidArgumentException $e, int $step, ?object $rule = null): array
    {
        $details = match (true) {
            $e instanceof self                                                => $e->details,
            $rule !== null && str_starts_with($rule::class, 'Whity\\Core\\') => ['code' => self::CHOOSE_WHO],
            default                                                           => [],
        };

        return $details === [] ? [] : $details + ['step' => $step];
    }
}
