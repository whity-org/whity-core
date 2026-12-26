<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use PDO;
use Whity\Core\Audience\ExplicitRuleResolver;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Form\SubmissionNames;
use Whity\Core\Group\GroupResolver;
use Whity\Core\Group\GroupRuleResolver;
use Whity\Core\Group\UserGroupRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Settings\SettingsService;

/**
 * The routing engine for the hourly check (WHIT-2118), which only gives a step
 * nobody can answer to whoever its rule names now.
 *
 * Its events reach the ordinary "waiting for you" notice and nothing else, so each
 * new person hears once.
 */
final class WorkerRouter
{
    private function __construct()
    {
    }

    public static function make(PDO $pdo, SettingsService $settings, NotificationDispatcher $notifications): DocumentRouter
    {
        $hooks = new HookManager();
        (new RoutingNotifications($notifications, $settings, null, new SubmissionNames($pdo)))->subscribe($hooks);
        $subjects = new RouteSubjectRegistry();
        $subjects->register(new DocumentRouteSubject($pdo));
        $subjects->register(new FormSubmissionRouteSubject($pdo));

        return new DocumentRouter(
            $pdo,
            new RouteRepository($pdo),
            new RouteStepRepository($pdo),
            new RouteEventRepository($pdo),
            new RouteRecipientRepository($pdo, $subjects),
            new RouteEdgeRepository($pdo),
            self::rules($pdo),
            $settings,
            $hooks,
            $subjects,
            new RouteSubjectVersionRepository($pdo),
        );
    }

    /** The worker's own catalogue, plugins' rules included, or core's rules where there is none. */
    private static function rules(PDO $pdo): RoutingRuleRegistry
    {
        try {
            $rules = \Whity\app(RoutingRuleRegistry::class);
            if ($rules instanceof RoutingRuleRegistry && $rules->get(RoutingRuleRegistry::KIND_ROLE) !== null) {
                return $rules;
            }
        } catch (\Throwable) {
            // Not a worker started from the command line.
        }
        $rules = new RoutingRuleRegistry();
        $rules->registerCoreRoutingRules(
            new RoleRuleResolver($pdo),
            new RoleBelowActorRuleResolver($pdo),
            new ExplicitRuleResolver(),
            new GroupRuleResolver(new GroupResolver($pdo, new UserGroupRepository($pdo), static fn (): RoutingRuleRegistry => $rules)),
        );

        return $rules;
    }
}
