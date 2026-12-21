<?php

declare(strict_types=1);

namespace Whity\Cli\Commands;

use PDO;
use Whity\Core\Audience\ExplicitRuleResolver;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Audit\AuditOrigin;
use Whity\Core\Document\Embed\DocumentEmbedRegistry;
use Whity\Core\Document\Fields\DocumentFieldRegistry;
use Whity\Core\Document\Issuing\WorkerDocumentParts;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\DocumentRouteSubject;
use Whity\Core\Document\Routing\RoleBelowActorRuleResolver;
use Whity\Core\Document\Routing\RoleRuleResolver;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteEventRepository;
use Whity\Core\Document\Routing\RouteFinaliser;
use Whity\Core\Document\Routing\RouteFinaliseService;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Document\Routing\RouteSubjectRegistry;
use Whity\Core\Document\Routing\RouteSubjectVersionRepository;
use Whity\Core\Document\Routing\RoutingRuleRegistry;
use Whity\Core\Document\RouteTemplate\RouteTemplateRepository;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\FormSubmissionRepository;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Form\SubmissionRouteMoves;
use Whity\Core\Group\GroupResolver;
use Whity\Core\Group\GroupRuleResolver;
use Whity\Core\Group\UserGroupRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Database\Database;

/**
 * Moves the open forms of one kind to another route, from the server
 * (WHIT-1714). Without `--apply` it only shows what would move.
 *
 *   whity-cli forms:move-route 12
 *   whity-cli forms:move-route 12 --to=4 --only=101,102 --apply
 */
final class FormsMoveRouteCommand implements NamedSubcommand, CommandHelp
{
    private const REASONS = [
        SubmissionRouteMoves::NOT_FOUND => 'not a response to this form',
        SubmissionRouteMoves::WITHDRAWN => 'withdrawn',
        SubmissionRouteMoves::NO_ROUTE => 'has no route',
        SubmissionRouteMoves::HAS_DOCUMENT => 'its route is on a document',
        SubmissionRouteMoves::SEVERAL_ROUTES => 'open on more than one route',
        SubmissionRouteMoves::FINALISING => 'its final document is made or being made',
        SubmissionRouteMoves::FINISHED => 'finished',
        SubmissionRouteMoves::SAME_ROUTE => 'already on this route',
        SubmissionRouteMoves::NOBODY => 'nobody would get it at the first step',
        SubmissionRouteMoves::TEMPLATE => 'the route can\'t be used',
    ];

    public function printHelp(string $commandName): bool
    {
        $this->showHelp();

        return true;
    }

    /** @return list<string> */
    public function knownFlags(): array
    {
        return ['--to', '--only', '--apply'];
    }

    /** @param list<string> $argv */
    public function execute(array $argv, string $commandName): int
    {
        return $this->run($argv, static fn (): PDO => Database::connect()->getPdo());
    }

    /**
     * @param list<string>    $argv
     * @param \Closure(): PDO $connect So bad arguments are refused before a connection is made.
     */
    public function run(array $argv, \Closure $connect): int
    {
        $formId = null;
        $templateId = null;
        $only = null;
        $apply = false;
        foreach ($argv as $arg) {
            if ($formId === null && ctype_digit($arg)) {
                $formId = (int) $arg;
            } elseif (preg_match('/^--to=([1-9][0-9]*)$/', $arg, $m) === 1) {
                $templateId = (int) $m[1];
            } elseif (preg_match('/^--only=([0-9]+(?:,[0-9]+)*)$/', $arg, $m) === 1) {
                $only = array_map(intval(...), explode(',', $m[1]));
            } elseif ($arg === '--apply') {
                $apply = true;
            } else {
                echo "Not understood: {$arg}\n\n";
                $this->showHelp();

                return 2;
            }
        }
        if ($formId === null) {
            $this->showHelp();

            return 2;
        }

        $pdo = $connect();
        $forms = new FormRepository($pdo);
        $tenantId = $forms->tenantOf($formId);
        $form = $tenantId === null ? null : $forms->find($tenantId, $formId);
        if ($tenantId === null || $form === null) {
            echo "No form has the id {$formId}.\n";

            return 1;
        }
        $templateId ??= $form['route_template_id'];
        if (!is_int($templateId)) {
            echo "This form has no route. Say which one with --to=ID.\n";

            return 1;
        }
        $templates = new RouteTemplateRepository($pdo);
        $template = $templates->findById($templateId, $tenantId);
        if ($template === null) {
            echo "Workspace {$tenantId} has no route template {$templateId}.\n";

            return 1;
        }

        $moves = self::moves($pdo, $templates);
        printf("Form %d \"%s\", workspace %d\n", $formId, LocalizedText::resolve($form['name']), $tenantId);
        printf("%s to route %d \"%s\"\n\n", $apply ? 'Moving' : 'What would move', $templateId, (string) $template['name']);
        $items = $moves->run($tenantId, $formId, $templateId, $only ?? $moves->openSubmissions($tenantId, $formId), $apply, null);

        $moved = 0;
        foreach ($items as $item) {
            $name = '#' . $item['submission_id'] . ($item['reference'] !== null ? ' ' . $item['reference'] : '');
            if (!$item['can_move']) {
                printf("  %s: stays, %s%s\n", $name, self::REASONS[$item['reason']] ?? $item['reason'], $item['message'] !== null ? ' (' . $item['message'] . ')' : '');
                continue;
            }
            $moved++;
            printf(
                "  %s: from \"%s\" (%s) to %s\n",
                $name,
                $item['from'] ?? '?',
                $item['waits_for_sender'] ? 'waiting for the sender' : ($item['from_step'] ?? '?'),
                $item['waits_for_sender'] ? 'waiting for the sender, then the first step' : sprintf('"%s", %d %s', $item['to_step'] ?? 'step 1', $item['people'], $item['people'] === 1 ? 'person' : 'people'),
            );
        }
        printf("\n%d %s, %d stay.\n", $moved, $apply ? 'moved' : 'can move', count($items) - $moved);
        if (!$apply && $moved > 0) {
            echo "Nothing was changed. Run it again with --apply to move them. Nobody is emailed.\n";
        }

        return 0;
    }

    private static function moves(PDO $pdo, RouteTemplateRepository $templates): SubmissionRouteMoves
    {
        $settings = new SettingsService(new GlobalSettingsRepository($pdo), new TenantSettingsRepository($pdo));
        $rules = new RoutingRuleRegistry();
        $rules->registerCoreRoutingRules(
            new RoleRuleResolver($pdo),
            new RoleBelowActorRuleResolver($pdo),
            new ExplicitRuleResolver(),
            new GroupRuleResolver(new GroupResolver($pdo, new UserGroupRepository($pdo), static fn (): RoutingRuleRegistry => $rules)),
        );
        $subjects = new RouteSubjectRegistry();
        $subjects->register(new DocumentRouteSubject($pdo));
        $subjects->register(new FormSubmissionRouteSubject($pdo));

        // A route that ends with a final document needs to know whether one can be
        // made here. Nothing is made by moving, so that is all it is asked.
        $parts = new WorkerDocumentParts($pdo, $settings, new HookManager(), new DocumentFieldRegistry(), new DocumentEmbedRegistry(), $_ENV, getenv('STORAGE_ROOT') ?: dirname(__DIR__, 3) . '/storage');
        $final = new class (static fn (int $tenant): bool => RouteFinaliser::pdfsCanBeMade($parts->flowRenderer(), $settings)($tenant)) implements RouteFinaliseService {
            /** @param \Closure(int): bool $available */
            public function __construct(private readonly \Closure $available)
            {
            }

            public function isAvailable(int $tenantId): bool
            {
                return ($this->available)($tenantId);
            }

            public function finalise(int $tenantId, int $routeId, bool $scheduleRetry = true): string
            {
                throw new \LogicException('Moving a form never makes its final document.');
            }

            public function defer(int $tenantId, int $routeId): void
            {
                throw new \LogicException('Moving a form never makes its final document.');
            }

            public function retry(int $tenantId, int $routeId): bool
            {
                return false;
            }
        };

        $routes = new RouteRepository($pdo);
        $steps = new RouteStepRepository($pdo);
        $events = new RouteEventRepository($pdo);
        $recipients = new RouteRecipientRepository($pdo);

        return new SubmissionRouteMoves(
            $pdo,
            new FormSubmissionRepository($pdo),
            $templates,
            // No HookManager: a move announces nothing.
            new DocumentRouter($pdo, $routes, $steps, $events, $recipients, new RouteEdgeRepository($pdo), $rules, $settings, null, $subjects, new RouteSubjectVersionRepository($pdo), $final),
            $routes,
            $steps,
            $events,
            $recipients,
            $settings,
            new AuditLogger($pdo, null, AuditOrigin::cli('forms:move-route')),
        );
    }

    private function showHelp(): void
    {
        echo "Usage: whity-cli forms:move-route <form-id> [--to=ROUTE-TEMPLATE-ID] [--only=ID,ID] [--apply]\n\n";
        echo "Moves the open responses of one form to another route. Without --apply it\n";
        echo "only shows what would move, and changes nothing.\n";
        echo "  --to=4        the route template to move to (the form's own by default)\n";
        echo "  --only=7,9    only these responses, by id\n";
        echo "  --apply       move them\n\n";
        echo "Each one starts at the new route's first step. One that waits for changes from\n";
        echo "the person who sent it goes on waiting for them. The old route stays in the\n";
        echo "record. Finished responses never move, and nobody is notified or emailed.\n";
    }
}
