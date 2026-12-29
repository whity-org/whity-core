<?php

declare(strict_types=1);

namespace Tests\Support;

use PhpToken;

/**
 * Every action core's own code writes to the activity log, read from the source
 * (WHIT-2159). It follows the action from `…audit…->record(` back through the
 * methods that take it as a parameter, the variables and constants that hold it
 * and the conditions that choose it.
 *
 * What it can't follow is in {@see self::$unread}, so a new way of writing an
 * entry shows up instead of being passed over.
 */
final class RecordedActions
{
    private const NAME = '/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)*[._]?$/D';

    /** @var array<string, string> action => where it is written; one built with a dot or a line at its end is only its beginning */
    public array $found = [];

    /** @var array<string, string> where => "file: the expression that gave no action" */
    public array $unread = [];

    /** @var array<string, list<PhpToken>> file => tokens without comments and spaces */
    private array $files = [];

    /** @var array<string, list<string>> "Class::CONST" => the texts in it */
    private array $constants = [];

    /** @var array<string, array{int, string}> "Class::method" => [place of the action among the parameters, its name] */
    private array $passing = ['AuditLogger::record' => [0, 'action']];

    /** @var array<string, true> the methods of {@see self::$passing} somebody calls with an action */
    private array $called = ['AuditLogger::record' => true];

    /** @param array<string, string> $sources file => PHP source */
    public function __construct(array $sources)
    {
        foreach ($sources as $file => $source) {
            // Where neither the log nor anything named like an event is written, there is nothing to read.
            if (stripos($source, 'audit') === false && preg_match("/'[a-z0-9_]+\\.[a-z0-9_.]+'/", $source) !== 1) {
                continue;
            }
            $this->files[$file] = array_values(array_filter(
                PhpToken::tokenize($source),
                static fn (PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG])
            ));
            $this->constantsOf($file);
        }
        do {
            $known = count($this->passing);
            foreach ($this->files as $file => $tokens) {
                $this->read($file, $tokens);
            }
        } while (count($this->passing) > $known);
        foreach (array_diff_key($this->passing, $this->called) as $method => $place) {
            $this->unread[$method] = 'nothing calls it with an action';
        }
        ksort($this->found);
    }

    /** Core's own source: `src/` and the front controller. */
    public static function ofCore(): self
    {
        $root = dirname(__DIR__, 2);
        $sources = ['public/index.php' => (string) file_get_contents($root . '/public/index.php')];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $sources[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = (string) file_get_contents($file->getPathname());
            }
        }

        return new self($sources);
    }

    private function constantsOf(string $file): void
    {
        $tokens = $this->files[$file];
        foreach ($tokens as $i => $token) {
            if ($token->is(T_CONST)) {
                for ($j = $i + 1; isset($tokens[$j]) && $tokens[$j]->text !== '='; $j++) {
                }
                $name = basename($file, '.php') . '::' . ($tokens[$j - 1]->text ?? '');
                $this->constants[$name] = [];
                for (; isset($tokens[$j]) && $tokens[$j]->text !== ';'; $j++) {
                    if ($tokens[$j]->is(T_CONSTANT_ENCAPSED_STRING)) {
                        $this->constants[$name][] = substr($tokens[$j]->text, 1, -1);
                    }
                }
            }
        }
    }

    /** @param list<PhpToken> $tokens */
    private function read(string $file, array $tokens): void
    {
        foreach ($tokens as $i => $token) {
            if ($token->text !== '(' || $i === 0 || ($tokens[$i - 2] ?? $token)->is(T_FUNCTION)) {
                continue;
            }
            $method = $tokens[$i - 1]->text;
            $before = $tokens[$i - 2] ?? $token;
            $class = $before->is(T_DOUBLE_COLON) ? self::className($file, $tokens[$i - 3]->text) : basename($file, '.php');
            $place = $before->is(T_DOUBLE_COLON) || ($tokens[$i - 3]->text ?? '') === '$this' ? $this->passing[$class . '::' . $method] ?? null : null;
            if ($method === 'record' && self::isLog($tokens, $i - 2)) {
                $place = [0, 'action'];
            } elseif ($place !== null) {
                $this->called[$class . '::' . $method] = true;
            }
            if ($place === null) {
                $this->readElsewhere($file, $tokens, $i);
                continue;
            }
            $argument = self::argument($tokens, $i, $place);
            if ($argument !== []) {
                $this->follow($file, $tokens, $i, $argument);
            }
        }
    }

    /**
     * A method of another object that passes an action on: its class isn't known here,
     * so only an action written out in the right place counts.
     *
     * @param list<PhpToken> $tokens
     */
    private function readElsewhere(string $file, array $tokens, int $open): void
    {
        if ($tokens[$open - 1]->text === 'record' || !($tokens[$open - 2] ?? $tokens[$open])->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
            return;
        }
        foreach ($this->passing as $method => $place) {
            if (!str_ends_with($method, '::' . $tokens[$open - 1]->text)) {
                continue;
            }
            $argument = self::argument($tokens, $open, $place);
            if (count($argument) === 1 && $argument[0]->is(T_CONSTANT_ENCAPSED_STRING) && self::isName(substr($argument[0]->text, 1, -1))) {
                $this->found[substr($argument[0]->text, 1, -1)] ??= $file . ':' . $tokens[$open]->line;
                $this->called[$method] = true;
            }
        }
    }

    /**
     * Whether what stands before the arrow is the activity log: `$this->audit?->`, `(new AuditLogger(…))->`.
     *
     * @param list<PhpToken> $tokens
     */
    private static function isLog(array $tokens, int $arrow): bool
    {
        if (!isset($tokens[$arrow - 1]) || !$tokens[$arrow]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
            return false;
        }
        $names = $tokens[$arrow - 1]->text;
        for ($i = $arrow - 1, $depth = 0; $i > 0 && ($depth > 0 || $i === $arrow - 1); $i--) {
            $depth += $tokens[$i]->text === ')' ? 1 : ($tokens[$i]->text === '(' ? -1 : 0);
            $names .= $depth > 0 ? $tokens[$i - 1]->text : '';
        }

        return stripos($names, 'audit') !== false;
    }

    /**
     * @param list<PhpToken>    $tokens
     * @param array{int,string} $place
     * @return list<PhpToken>
     */
    private static function argument(array $tokens, int $open, array $place): array
    {
        $arguments = [[]];
        for ($i = $open + 1, $depth = 0; isset($tokens[$i]); $i++) {
            $text = $tokens[$i]->text;
            if ($depth === 0 && $text === ')') {
                break;
            }
            $depth += in_array($text, ['(', '[', '{'], true) ? 1 : (in_array($text, [')', ']', '}'], true) ? -1 : 0);
            if ($depth === 0 && $text === ',') {
                $arguments[] = [];
                continue;
            }
            $arguments[count($arguments) - 1][] = $tokens[$i];
        }
        foreach ($arguments as $argument) {
            if (($argument[1]->text ?? '') === ':' && $argument[0]->text === $place[1]) {
                return array_slice($argument, 2);
            }
        }
        $at = $arguments[$place[0]] ?? [];

        return ($at[1]->text ?? '') === ':' ? [] : $at;
    }

    /**
     * @param list<PhpToken> $tokens
     * @param list<PhpToken> $expression
     */
    private function follow(string $file, array $tokens, int $at, array $expression, int $deep = 0): void
    {
        $where = $file . ':' . $tokens[$at]->line;
        $read = false;
        foreach ($expression as $i => $token) {
            if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $name = substr($token->text, 1, -1);
                if (self::isName($name)) {
                    $this->found[$name] ??= $where;
                    $read = true;
                }
            } elseif ($token->is(T_DOUBLE_COLON) && isset($expression[$i + 1])) {
                foreach ($this->constants[self::className($file, $expression[$i - 1]->text) . '::' . $expression[$i + 1]->text] ?? [] as $name) {
                    if (self::isName($name)) {
                        $this->found[$name] ??= $where;
                        $read = true;
                    }
                }
            }
        }
        if (!$read && count($expression) === 1 && $expression[0]->is(T_VARIABLE) && $deep < 3) {
            $read = $this->followVariable($file, $tokens, $at, $expression[0]->text, $deep);
        }
        if (!$read) {
            $this->unread[$where] = $file . ': ' . implode('', array_map(static fn (PhpToken $t): string => $t->text, $expression));
        } else {
            unset($this->unread[$where]);
        }
    }

    /** A class is known by its last name, which is also its file's. */
    private static function className(string $file, string $written): string
    {
        return in_array($written, ['self', 'static'], true) ? basename($file, '.php') : substr($written, (int) strrpos('\\' . $written, '\\'));
    }

    private static function isName(string $text): bool
    {
        return str_contains($text, '.') && preg_match(self::NAME, $text) === 1;
    }

    /** @param list<PhpToken> $tokens */
    private function followVariable(string $file, array $tokens, int $at, string $variable, int $deep): bool
    {
        // Back to the function this stands in: its own values first, then its parameters.
        for ($start = $at; $start > 0 && !($tokens[$start]->is(T_FUNCTION) && $tokens[$start + 1]->is(T_STRING)); $start--) {
        }
        $body = $start;
        $place = null;
        if ($tokens[$start]->is(T_FUNCTION)) {
            for ($body = $start + 3, $depth = 0, $count = 0; $depth > 0 || $tokens[$body]->text !== ')'; $body++) {
                $text = $tokens[$body]->text;
                $depth += in_array($text, ['(', '['], true) ? 1 : (in_array($text, [')', ']'], true) ? -1 : 0);
                $count += $depth === 0 && $text === ',' ? 1 : 0;
                $place = $depth === 0 && $text === $variable ? $count : $place;
            }
        }
        for ($i = $at; $i > $body; $i--) {
            // `$action = …;`, or the list a `foreach` takes it from.
            $isValue = $tokens[$i]->text === '=' && $tokens[$i - 1]->text === $variable;
            if (!$isValue && !($tokens[$i]->is(T_AS) && self::isTakenFrom($tokens, $i, $variable))) {
                continue;
            }
            $value = [];
            for ($j = $isValue ? $i + 1 : $i - 1; !in_array($tokens[$j]->text, [';', '('], true) || ($isValue && $tokens[$j]->text === '('); $j += $isValue ? 1 : -1) {
                $value[] = $tokens[$j];
            }
            $this->follow($file, $tokens, $at, $value, $deep + 1);

            return !isset($this->unread[$file . ':' . $tokens[$at]->line]);
        }
        if ($place === null) {
            return false;
        }
        $this->passing[basename($file, '.php') . '::' . $tokens[$start + 1]->text] = [$place, substr($variable, 1)];
        for ($i = $start; $i < $body; $i++) {
            if ($tokens[$i]->text === $variable && $tokens[$i + 1]->text === '=' && $tokens[$i + 2]->is(T_CONSTANT_ENCAPSED_STRING)) {
                $this->follow($file, $tokens, $i, [$tokens[$i + 2]], $deep + 1);
            }
        }

        return true;
    }

    /** @param list<PhpToken> $tokens */
    private static function isTakenFrom(array $tokens, int $as, string $variable): bool
    {
        for ($i = $as + 1; !in_array($tokens[$i]->text, ['{', ':'], true); $i++) {
            if ($tokens[$i]->text === $variable) {
                return true;
            }
        }

        return false;
    }
}
