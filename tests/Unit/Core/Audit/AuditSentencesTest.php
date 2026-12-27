<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Audit;

use PHPUnit\Framework\TestCase;
use Tests\Support\RecordedActions;
use Whity\Core\Audit\AuditExportFields;
use Whity\Core\Audit\AuditSentences;

/** Every event core records has words a person can read, in English and Arabic (WHIT-2159). */
final class AuditSentencesTest extends TestCase
{
    /** Events whose name is put together as they are written: its beginning => the endings it can have. */
    private const BUILT = [
        'data_type.' => ['trash', 'restore', 'retire', 'delete'],
        'documents.agent_request.' => ['done', 'failed', 'stopped'],
        'documents.suggestion.' => ['accepted', 'rejected'],
        'identity.' => ['account_closed', 'account_reopened', 'account_deleted'],
        'notification.delivery.' => ['sent', 'failed'],
        'printing.job_' => ['sent', 'failed', 'unknown', 'expired', 'cancelled'],
        'route.opinion_note_' => ['kept', 'edited', 'removed'],
    ];

    /** Where the events are a plugin's own, which no list of core's can know. */
    private const PLUGINS_OWN = [
        'src/Core/Audit/AuditLogger.php: $action',
        'src/Core/Audit/HostAuditTrail.php: $canonical',
    ];

    private static ?RecordedActions $recorded = null;

    public function testEveryEventCoreRecordsHasASentence(): void
    {
        $without = [];
        foreach (self::actions() as $action => $where) {
            if (AuditSentences::template($action) === null) {
                $without[] = "{$action} ({$where})";
            }
        }

        self::assertSame([], $without, 'add a sentence in AuditSentences, in its list of keys and in database/i18n/ar/admin.json');
    }

    public function testEveryWayOfRecordingIsRead(): void
    {
        $recorded = self::recorded();
        $unread = array_values(array_unique($recorded->unread));
        sort($unread);

        self::assertSame(self::PLUGINS_OWN, $unread, 'the event recorded there can’t be told from the source');
        self::assertGreaterThan(350, count($recorded->found), 'the reader still finds what core records');
        $built = array_values(array_filter(array_keys($recorded->found), static fn (string $name): bool => preg_match('/[._]$/D', $name) === 1));
        sort($built);
        self::assertSame(array_keys(self::BUILT), $built, 'say in BUILT which endings the name can have');
    }

    public function testTheReaderFollowsAnActionToWhereItIsWritten(): void
    {
        $read = new RecordedActions(['src/Sample.php' => <<<'PHP'
            <?php
            final class Sample {
                public const AUDIT_DONE = 'sample.constant';
                private const BOTH = ['a' => ['sample.on', 'sample.off']];
                public function go(bool $yes, string $given): void {
                    // $this->audit->record('sample.comment');
                    $this->audit?->record('sample.plain', []);
                    $this->auditLogger->record(self::AUDIT_DONE);
                    $this->audit->record($yes ? 'sample.yes' : 'sample.no');
                    $this->audit->record(self::BOTH['a'][0]);
                    $action = 'sample.variable';
                    $this->audit->record($action);
                    $this->audit->record('sample.built_' . $given);
                    $this->note(1, 'sample.passed');
                    $this->note(action: 'sample.named', id: 1);
                    $this->limits->record('sample.not_the_log');
                    $this->audit->record($this->unknown());
                }
                private function note(int $id, string $action = 'sample.default'): void { $this->audit->record($action); }
            }
            PHP]);

        self::assertSame([
            'sample.built_', 'sample.constant', 'sample.default', 'sample.named', 'sample.no', 'sample.off',
            'sample.on', 'sample.passed', 'sample.plain', 'sample.variable', 'sample.yes',
        ], array_keys($read->found));
        self::assertSame(['src/Sample.php: $this->unknown()'], array_values($read->unread));
    }

    public function testEverySentenceIsInTheListAndInArabic(): void
    {
        $root = dirname(__DIR__, 4);
        $listed = (string) file_get_contents($root . '/src/Core/Audit/AuditSentences.php');
        /** @var array{keys: array<string, string>} $arabic */
        $arabic = json_decode((string) file_get_contents($root . '/database/i18n/ar/admin.json'), true);

        foreach (self::templates() as $action => $english) {
            $key = AuditSentences::key($action);
            self::assertStringContainsString(" *   {$key} = {$english}", $listed);
            $words = $arabic['keys'][$key] ?? '';
            self::assertMatchesRegularExpression('/\p{Arabic}/u', $words, $key);
            foreach (['{actor}', '{target}'] as $name) {
                if (str_contains($words, $name)) {
                    self::assertStringContainsString($name, $english, "{$key} names somebody the English doesn’t");
                }
            }
        }
    }

    public function testAnUploadIsToldByHowItEnded(): void
    {
        $said = static fn (?string $result): ?string => AuditSentences::template(AuditSentences::wordsFor('plugin.upload', ['result' => $result]));

        self::assertCount(3, array_unique([$said('staged'), $said('rejected'), $said(null)]));
        self::assertSame($said(null), $said('something else'));
        self::assertSame('plugin.enable', AuditSentences::wordsFor('plugin.enable', ['result' => 'enabled']));
    }

    public function testTheExportListsOnlyKnownEvents(): void
    {
        self::assertSame([], array_diff(array_keys(AuditExportFields::FIELDS), array_keys(self::templates())));
    }

    public function testTheExportLeavesOutWhatIsNotListedOrNotACode(): void
    {
        self::assertSame(
            ['plugin' => 'Learnco', 'result' => 'staged', 'size_bytes' => 12, 'sha256' => 'ab12'],
            AuditExportFields::of('plugin.upload', ['sha256' => 'ab12', 'size_bytes' => 12, 'result' => 'staged', 'plugin' => 'Learnco', 'by' => 'Sami'])
        );
        self::assertSame(['changes' => ['mail.host', 'mail.password']], AuditExportFields::of('settings.changed', [
            'changes' => [['key' => 'mail.host', 'from' => 'a', 'to' => 'b'], ['key' => 'mail.password', 'changed' => true]],
        ]));
        self::assertSame(['changes' => ['name']], AuditExportFields::of('api_key.changed', ['changes' => ['name' => ['from' => 'Old', 'to' => 'New']]]));
        self::assertSame(['last_refused_at' => '2026-12-28 10:00:00'], AuditExportFields::of('auth.login.email_limited', ['last_refused_at' => '2026-12-28 10:00:00', 'email' => 'a…@example.com']));
        self::assertSame([], AuditExportFields::of('auth.login.failure', ['reason' => 'what somebody typed', 'via' => 'sami@example.com', 'email' => 'a…@example.com']));
        $list = ['tool' => 'whatever-the-app-sent', 'list_of' => 2];
        self::assertSame(['outcome' => 'refused', 'list_of' => 2], AuditExportFields::of('mcp.tools.call', $list + ['outcome' => 'refused']));
        self::assertSame('whatever-the-app-sent', AuditExportFields::of('mcp.tools.call', $list + ['outcome' => 'waiting'])['tool']);
        self::assertSame([], AuditExportFields::of('northwind.order.made', ['total' => 5]));
    }

    /** @return array<string, string> action => where it is recorded, with every ending of the built ones */
    private static function actions(): array
    {
        $actions = [];
        foreach (self::recorded()->found as $name => $where) {
            foreach (self::BUILT[$name] ?? [''] as $ending) {
                $actions[$name . $ending] = $where;
            }
        }

        return $actions;
    }

    private static function recorded(): RecordedActions
    {
        return self::$recorded ??= RecordedActions::ofCore();
    }

    /** @return array<string, string> */
    private static function templates(): array
    {
        /** @var array<string, string> $templates */
        $templates = (new \ReflectionClassConstant(AuditSentences::class, 'TEMPLATES'))->getValue();

        return $templates;
    }
}
