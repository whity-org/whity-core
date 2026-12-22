<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\TestCase;
use Whity\Http\CredentialRefusal;

/**
 * WHIT-1759: the API clients answer a plain 401 by renewing the session and
 * sending the request again. A wrong password or code must not be sent again,
 * so every 401 in src/ is either known to be about the session or built by
 * CredentialRefusal, which marks it.
 */
final class CredentialRefusalGuardTest extends TestCase
{
    /** What a 401 says when the session is missing or over; signing in or renewing fixes it. */
    private const ABOUT_THE_SESSION = [
        "'Unauthenticated'",
        "'Unauthorized'",
        "'Authentication required'",
        "'Authenticated user is required'",
        "'Invalid token claims'",
        "'Invalid token payload'",
        "'Invalid or expired token'",
        "'Missing or invalid Authorization header'",
        "'Unresolved tenant context'",
        "'Tenant switching requires a current-session token'",
        "'Sign in to see your account.'",
        "'Sign in to send this form'",
        "'Sign in to set up this workspace.'",
        "'Sign in to choose a template.'",
        "'Sign in to change a template\\'s items.'",
        'self::SIGN_IN',
    ];

    public function testEveryUnmarked401IsAboutTheSession(): void
    {
        $seen = 0;
        $wrong = [];
        $root = dirname(__DIR__, 3) . '/src';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php' || $file->getFilename() === 'CredentialRefusal.php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (!str_contains($code, '401')) {
                continue;
            }
            foreach (self::plain401s($code) as [$line, $message]) {
                ++$seen;
                if (!in_array($message, self::ABOUT_THE_SESSION, true)) {
                    $wrong[] = substr($file->getPathname(), strlen($root) + 1) . ':' . $line . ' ' . $message;
                }
            }
        }

        self::assertGreaterThan(100, $seen, 'The scan found almost no 401s, so it no longer reads the code.');
        self::assertSame([], $wrong, 'Use CredentialRefusal::error() when a 401 is about a wrong password, code or key. '
            . 'Only a 401 that signing in again fixes belongs in ABOUT_THE_SESSION.');
    }

    public function testTheScanSeesAnUnmarkedAnswerAndSkipsAMarkedOne(): void
    {
        self::assertSame([[2, "'Wrong code'"]], self::plain401s("<?php\nreturn Response::error('Wrong code', 401);"));
        self::assertSame([[2, "['error' => 'No']"]], self::plain401s("<?php\nreturn Response::json(['error' => 'No'], 401);"));
        self::assertSame([[2, '401']], self::plain401s("<?php\nreturn new Response(401, '');"));
        self::assertSame([], self::plain401s("<?php\nreturn CredentialRefusal::error('Wrong code');"));
        self::assertSame([], self::plain401s("<?php\nreturn CredentialRefusal::mark(FieldValidator::refusal('Code needed', [], [], 401));"));
    }

    public function testTheMarkKeepsTheAnswer(): void
    {
        $answer = CredentialRefusal::error('Wrong code', ['code' => 'invalid']);

        self::assertSame(401, $answer->getStatusCode());
        self::assertSame('{"error":"Wrong code","details":{"code":"invalid"}}', $answer->getBody());
        self::assertSame(CredentialRefusal::VALUE, $answer->getHeaders()[strtolower(CredentialRefusal::HEADER)] ?? null);
    }

    /**
     * Responses built with a literal 401 outside CredentialRefusal::mark().
     *
     * @return list<array{int, string}> Line and first argument.
     */
    private static function plain401s(string $code): array
    {
        $finder = new NodeFinder();
        $printer = new Standard();
        $ast = (new ParserFactory())->createForHostVersion()->parse($code) ?? [];
        $marked = [];
        foreach ($finder->findInstanceOf($ast, Node\Expr\StaticCall::class) as $call) {
            if ($call->class instanceof Node\Name && $call->class->getLast() === 'CredentialRefusal') {
                foreach ($finder->findInstanceOf($call->args, Node\Expr\StaticCall::class) as $inner) {
                    $marked[spl_object_id($inner)] = true;
                }
            }
        }
        $found = [];
        $calls = $finder->find($ast, static fn (Node $n): bool => ($n instanceof Node\Expr\StaticCall
                && $n->name instanceof Node\Identifier && in_array($n->name->name, ['error', 'json', 'refusal'], true))
            || ($n instanceof Node\Expr\New_ && $n->class instanceof Node\Name && str_ends_with($n->class->getLast(), 'Response')));
        foreach ($calls as $call) {
            assert($call instanceof Node\Expr\StaticCall || $call instanceof Node\Expr\New_);
            if (isset($marked[spl_object_id($call)])) {
                continue;
            }
            foreach ($call->getArgs() as $arg) {
                if ($arg->value instanceof Node\Scalar\Int_ && $arg->value->value === 401) {
                    $found[] = [$call->getStartLine(), $printer->prettyPrintExpr($call->getArgs()[0]->value)];
                }
            }
        }

        return $found;
    }
}
