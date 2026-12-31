<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

/**
 * The short name an assistant gives itself when several of them share one
 * connection (WHIT-2282): "Marketing", "Stock count".
 *
 * A LABEL, NEVER AN IDENTITY. Whity can't check it. It is always shown in
 * quotation marks after the real name of the app or agent that is connected
 * ({@see self::beside()}), so it can't pass for a person, another app or Whity,
 * and it never decides what the assistant may do. It only keeps the questions
 * of one apart from those of another on the same connection.
 */
final class AskerName
{
    public const MAX_LENGTH = 30;

    private function __construct(
        /** As it is shown; empty for none. */
        public readonly string $shown,
        /** What tells two names apart: capitals and spaces don't. Empty for none. */
        public readonly string $key,
    ) {
    }

    public static function none(): self
    {
        return new self('', '');
    }

    /** @throws \InvalidArgumentException with what to put right */
    public static function from(mixed $sent): self
    {
        if ($sent === null || $sent === '') {
            return self::none();
        }
        $name = is_string($sent) ? ProposalDoubts::line($sent) : null;
        // Letters, digits and plain joiners: no quotation marks or brackets that would close the ones around it, nothing invisible.
        if ($name === null || mb_strlen($name) > self::MAX_LENGTH || preg_match('/^[\p{L}\p{N}][\p{L}\p{M}\p{N} &+._-]*$/u', $name) !== 1) {
            throw new \InvalidArgumentException('name is a short word for you, such as "Marketing": letters and digits, at most ' . self::MAX_LENGTH . ' characters.');
        }
        $plain = mb_strtolower($name);
        $letters = (string) preg_replace('/[^\p{L}\p{N}]/u', '', $plain);
        // Letters that only look Latin ("Whіty"), too.
        $mixed = preg_match('/\p{Latin}/u', $name) === 1 && preg_match('/\p{Cyrillic}|\p{Greek}|[\x{FF00}-\x{FFEF}]/u', $name) === 1;
        if ($mixed || str_contains($letters, 'whity')) {
            throw new \InvalidArgumentException('name says which assistant you are. Do not use the name of Whity, of a person or of another app.');
        }

        return new self($name, $plain);
    }

    /** The app's real name with the label after it: `Claude (“Marketing”)`. */
    public static function beside(string $app, string $shown, bool $arabic = false): string
    {
        return match (true) {
            $shown === '' => $app,
            $arabic => "{$app} («\u{2068}{$shown}\u{2069}»)",
            default => "{$app} (“\u{2068}{$shown}\u{2069}”)",
        };
    }
}
