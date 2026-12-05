<?php

declare(strict_types=1);

namespace Whity\Sdk\Tenant;

/**
 * Every text a piece of PHP source builds, as the program would build it
 * (SDK 1.194): escapes decoded, literals joined exactly, and a choice between
 * two literals (`$lock ? ' FOR UPDATE' : ''`) read as both. Anything else joined
 * in, such as a variable, a constant or a call, is a {@see self::HOLE}.
 *
 * Used for {@see PlatformPredicate}, which needs to know what a statement is,
 * not only which words it has.
 *
 * @internal
 *
 * @phpstan-type Piece array{kind: string, text: string, line: int}
 * @phpstan-type Text  array{variants: list<string>, line: int, lines: list<int>, whole: bool, key: bool}
 */
final class SqlInPhp
{
    /** Stands for text this class can't know. */
    public const HOLE = "\x01";

    private const MOST_VARIANTS = 32;

    private const TEXT = 'text';
    private const NAME = 'name';
    private const OTHER = 'other';

    /** @var list<Piece> */
    private array $pieces;

    /** @var array<int, int> where each bracket's partner is, both ways */
    private array $partner = [];

    /** @var array<int, true> the literals already read */
    private array $read = [];

    /** @param list<\PhpToken> $tokens */
    private function __construct(array $tokens)
    {
        $this->pieces = self::pieces($tokens);
        $open = [];
        foreach ($this->pieces as $i => $piece) {
            if ($piece['kind'] !== self::OTHER) {
                continue;
            }
            if (in_array($piece['text'], ['(', '[', '{', '#['], true)) {
                $open[] = $i;
            } elseif (in_array($piece['text'], [')', ']', '}'], true) && $open !== []) {
                $from = array_pop($open);
                $this->partner[$from] = $i;
                $this->partner[$i] = $from;
            }
        }
    }

    /**
     * `whole` says the text is an argument of a method call as it stands, so
     * nothing is added to it before it is used. `key` says it is an array's key.
     *
     * @param list<\PhpToken> $tokens
     * @return list<Text>
     */
    public static function texts(array $tokens): array
    {
        $self = new self($tokens);
        $out = [];
        foreach ($self->pieces as $i => $piece) {
            if ($piece['kind'] !== self::TEXT || isset($self->read[$i])) {
                continue;
            }
            $before = $self->read;
            $start = $self->start($i);
            [$variants, $end] = $self->expression($start, false);
            $whole = isset($self->read[$i]) && $self->isArgument($start, $end);
            if (!isset($self->read[$i])) {
                $self->read[$i] = true;
                $variants = [$piece['text']];
            }
            $lines = [];
            foreach (array_keys(array_diff_key($self->read, $before)) as $at) {
                $lines[$self->pieces[$at]['line']] = true;
            }
            ksort($lines);
            $out[] = ['variants' => $variants, 'line' => $piece['line'], 'lines' => array_keys($lines), 'whole' => $whole, 'key' => ($self->pieces[$end]['text'] ?? '') === '=>' && $self->pieces[$end]['kind'] === self::OTHER];
        }

        return $out;
    }

    /** What a quoted PHP string holds. */
    public static function decode(string $literal): string
    {
        $literal = ltrim($literal, 'bB');
        $inside = substr($literal, 1, -1);

        return ($literal[0] ?? '') === "'" ? strtr($inside, ['\\\\' => '\\', "\\'" => "'"]) : self::escapes($inside, true);
    }

    /** What the text between the quotes of a double-quoted string or a heredoc holds. */
    public static function escapes(string $text, bool $quoted): string
    {
        return (string) preg_replace_callback(
            '/\\\\(?:([nrtvef\\\\$"])|([0-7]{1,3})|x([0-9A-Fa-f]{1,2})|u\{([0-9A-Fa-f]+)\})/',
            static function (array $m) use ($quoted): string {
                if ($m[1] === '"' && !$quoted) {
                    return $m[0];
                }

                return match (true) {
                    ($m[4] ?? '') !== '' => (string) mb_chr((int) hexdec($m[4]), 'UTF-8'),
                    ($m[3] ?? '') !== '' => chr((int) hexdec($m[3])),
                    ($m[2] ?? '') !== '' => chr((int) octdec($m[2]) & 0xFF),
                    default => ['n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\v", 'e' => "\e", 'f' => "\f"][$m[1]] ?? $m[1],
                };
            },
            $text
        );
    }

    // ---- reading the source ----

    /**
     * The tokens without spaces and comments, each string as one piece.
     *
     * @param list<\PhpToken> $tokens
     * @return list<Piece>
     */
    private static function pieces(array $tokens): array
    {
        $pieces = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML])) {
                continue;
            }
            if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $pieces[] = ['kind' => self::TEXT, 'text' => self::decode($token->text), 'line' => $token->line];
                continue;
            }
            if ($token->text === '"' || $token->is(T_START_HEREDOC)) {
                $heredoc = $token->is(T_START_HEREDOC);
                $raw = $heredoc && str_contains($token->text, "'");
                $text = '';
                for ($i++; $i < $count && !($heredoc ? $tokens[$i]->is(T_END_HEREDOC) : $tokens[$i]->text === '"'); $i++) {
                    if ($tokens[$i]->is(T_ENCAPSED_AND_WHITESPACE)) {
                        $text .= $raw ? $tokens[$i]->text : self::escapes($tokens[$i]->text, !$heredoc);
                        continue;
                    }
                    $text .= self::HOLE;
                    if ($tokens[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                        for ($depth = 1; $depth > 0 && $i + 1 < $count;) {
                            $inside = $tokens[++$i];
                            $depth += $inside->text === '{' || $inside->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) ? 1 : ($inside->text === '}' ? -1 : 0);
                        }
                    }
                }
                $pieces[] = ['kind' => self::TEXT, 'text' => $text, 'line' => $token->line];
                continue;
            }
            $pieces[] = [
                'kind' => $token->is([T_STRING, T_VARIABLE, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STATIC]) ? self::NAME : self::OTHER,
                'text' => $token->text,
                'line' => $token->line,
            ];
        }

        return $pieces;
    }

    // ---- expressions ----

    /** Where the expression a literal is in begins: after what opened or set it. */
    private function start(int $at): int
    {
        for ($i = $at - 1; $i >= 0; $i--) {
            ['kind' => $kind, 'text' => $text] = $this->pieces[$i];
            if ($kind !== self::OTHER) {
                continue;
            }
            if (in_array($text, [')', ']'], true) && isset($this->partner[$i])) {
                $i = $this->partner[$i];
                continue;
            }
            if ($text === '(' && $this->groups($i)) {
                continue;
            }
            if ($this->ends($i) || in_array($text, ['(', '[', '#['], true) || ($text === ':' && $this->namesArgument($i))
                || (str_ends_with($text, '=') && !in_array($text, ['==', '===', '!=', '!==', '<=', '>='], true))
                || in_array(strtolower($text), ['return', 'echo', 'print', 'throw', 'yield', 'case', 'const', 'else', 'do'], true)
                || str_starts_with($text, '<?')) {
                return $i + 1;
            }
        }

        return 0;
    }

    private function ends(int $i): bool
    {
        return $this->pieces[$i]['kind'] === self::OTHER && in_array($this->pieces[$i]['text'], [',', ';', ')', ']', '}', '{', '=>'], true);
    }

    /** Whether this bracket only groups, rather than holding arguments. */
    private function groups(int $open): bool
    {
        $before = $this->pieces[$open - 1] ?? null;
        if ($before === null || $before['kind'] !== self::OTHER) {
            return $before === null;
        }
        if (in_array(strtolower($before['text']), ['return', 'echo', 'print', 'throw', 'yield'], true)) {
            return true;
        }

        return !in_array($before['text'], [')', ']', '}'], true) && preg_match('/^[a-z_]+$/i', $before['text']) !== 1;
    }

    /** Whether this colon is the one of `sql: '...'`, not of a choice. */
    private function namesArgument(int $colon): bool
    {
        $name = $this->pieces[$colon - 1] ?? null;

        return $name !== null && $name['kind'] !== self::TEXT && preg_match('/^[A-Za-z_]\w*$/', $name['text']) === 1
            && in_array($this->pieces[$colon - 2]['text'] ?? '', ['(', ','], true);
    }

    /**
     * Everything the expression from `$i` on may be, and where it ends.
     *
     * @return array{0: list<string>, 1: int}
     */
    private function expression(int $i, bool $untilColon): array
    {
        $variants = [''];
        $count = count($this->pieces);
        for (; $i < $count; $i++) {
            $piece = $this->pieces[$i];
            if ($piece['kind'] === self::TEXT) {
                $this->read[$i] = true;
                $variants = self::joined($variants, [$piece['text']]);
                continue;
            }
            if ($this->ends($i) || ($untilColon && $piece['text'] === ':')) {
                break;
            }
            if ($piece['text'] === '.') {
                continue;
            }
            if ($piece['text'] === '?') {
                // What came before only chose between the two.
                [$yes, $colon] = $this->expression($i + 1, true);
                [$no, $end] = $this->expression($colon + 1, $untilColon);

                return [array_values(array_unique([...($colon === $i + 1 ? [self::HOLE] : $yes), ...$no])), $end];
            }
            $close = $this->partner[$i] ?? null;
            if ($piece['text'] === '(' && $close !== null && $this->groups($i)) {
                [$inside, $end] = $this->expression($i + 1, false);
                $variants = self::joined($variants, $end === $close ? $inside : [self::HOLE]);
                $i = $close;
                continue;
            }
            if ($close !== null) {
                // Arguments or an index: the literals in it are texts of their own.
                $i = $close;
            }
            $variants = self::joined($variants, [self::HOLE]);
        }

        return [$variants, $i];
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     * @return list<string>
     */
    private static function joined(array $left, array $right): array
    {
        if (count($left) * count($right) > self::MOST_VARIANTS) {
            // Too many choices to follow, so it counts as text nobody knows.
            return [implode(self::HOLE, [...$left, ...$right])];
        }
        $out = [];
        foreach ($left as $l) {
            foreach ($right as $r) {
                $out[] = $l . $r;
            }
        }

        return $out;
    }

    private function isArgument(int $start, int $end): bool
    {
        if (!in_array($this->pieces[$end]['text'] ?? '', [',', ')'], true)) {
            return false;
        }
        for ($i = $start - 1; $i >= 0; $i--) {
            ['kind' => $kind, 'text' => $text] = $this->pieces[$i];
            if ($kind !== self::OTHER) {
                continue;
            }
            if (in_array($text, [')', ']', '}'], true) && isset($this->partner[$i])) {
                $i = $this->partner[$i];
                continue;
            }
            if ($text === '(') {
                // A plain function such as sprintf() or implode() makes another text of it.
                return ($this->pieces[$i - 1]['kind'] ?? '') === self::NAME && in_array($this->pieces[$i - 2]['text'] ?? '', ['->', '?->', '::'], true);
            }
            if (in_array($text, ['[', '{', ';', '=>', '='], true)) {
                return false;
            }
        }

        return false;
    }
}
