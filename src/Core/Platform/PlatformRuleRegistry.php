<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Core\Container\HostWiredService;
use Whity\Sdk\Platform\PlatformRule;

/**
 * The rules a platform can set: core's, and those plugins add (WHIT-1519, design
 * section 45 §4.3).
 *
 * Core's keys are all here from the start, so a plugin can read one before the
 * block that uses it is built. `inUse` says whether anything in core follows it
 * yet; the owner is only shown the ones that are, since a switch that does
 * nothing is a lie. The milestone that builds a block turns its rules on here.
 */
final class PlatformRuleRegistry implements HostWiredService
{
    public const COMMISSION = 'commission.default';

    /** Core rules whose block is not built yet (MK2, MK4, MK7, MK11, MK12). */
    private const LATER = [
        'vendor.verification.required', 'orders.auto_accept_after_minutes', 'orders.cancel_window_minutes', 'payouts.schedule',
        'payouts.min_minor', 'customers.share_contact_on_order', 'reviews.require_purchase', 'posts.require_approval',
    ];

    /** @var array<string, array{rule: PlatformRule, source: string}> */
    private array $rules = [];

    /**
     * @param (\Closure(?int): list<PlatformPart>)|null $plugins what plugins add: those on in a workspace, or with null
     *                                                            every running one's, so a value set earlier keeps its meaning
     */
    public function __construct(private readonly ?\Closure $plugins = null)
    {
        foreach (self::core() as $rule) {
            $this->rules[$rule->key] = ['rule' => $rule, 'source' => 'core'];
        }
    }

    /**
     * Add a plugin's rule. The key has to start with the plugin's own prefix, so
     * no plugin can redefine core's commission or another plugin's fee.
     */
    public function register(string $plugin, string $prefix, PlatformRule $rule): void
    {
        if ($prefix === '' || !str_starts_with($rule->key, $prefix . '.')) {
            throw new \InvalidArgumentException("{$plugin}: the rule {$rule->key} has to start with '{$prefix}.'");
        }
        $owner = $this->rules[$rule->key]['source'] ?? $plugin;
        if ($owner !== $plugin) {
            throw new \InvalidArgumentException("{$plugin}: the rule {$rule->key} is already {$owner}'s");
        }
        $this->rules[$rule->key] = ['rule' => $rule, 'source' => $plugin];
    }

    public function get(string $key): ?PlatformRule
    {
        return $this->with(null)[$key]['rule'] ?? null;
    }

    /**
     * The rules a platform's owner can set: plugins' while they are on there.
     *
     * @return list<array{rule: PlatformRule, source: string, inUse: bool}>
     */
    public function all(?int $ownerTenantId = null): array
    {
        return array_values(array_map(
            static fn (array $r): array => $r + ['inUse' => $r['source'] !== 'core' || !in_array($r['rule']->key, self::LATER, true)],
            $this->with($ownerTenantId)
        ));
    }

    /** @return array<string, array{rule: PlatformRule, source: string}> */
    private function with(?int $ownerTenantId): array
    {
        $rules = $this->rules;
        foreach ($this->plugins === null ? [] : ($this->plugins)($ownerTenantId) as $part) {
            foreach ($part->rules as $rule) {
                // PlatformPart has checked that a key starts with its plugin's name.
                $rules[$rule->key] ??= ['rule' => $rule, 'source' => $part->plugin];
            }
        }

        return $rules;
    }

    /** @return list<PlatformRule> */
    private static function core(): array
    {
        return [
            new PlatformRule(
                self::COMMISSION,
                PlatformRule::INT,
                0,
                ['en' => 'Commission', 'ar' => 'العمولة'],
                ['en' => 'Your share of what a vendor sells on the platform, unless its plan or the vendor itself has another.', 'ar' => 'حصتك مما يبيعه التاجر على المنصة، ما لم يكن لخطته أو له نسبة أخرى.'],
                0,
                10000,
                unit: 'percent'
            ),
            new PlatformRule(
                'vendor.verification.required',
                PlatformRule::BOOL,
                false,
                ['en' => 'Verify vendors before they sell', 'ar' => 'التحقق من التجار قبل البيع'],
            ),
            new PlatformRule(
                'orders.auto_accept_after_minutes',
                PlatformRule::INT,
                0,
                ['en' => 'Accept an order by itself after', 'ar' => 'قبول الطلب تلقائيًا بعد'],
                ['en' => '0 waits for the vendor.', 'ar' => 'يعني 0 انتظار التاجر.'],
                0,
                1440,
                unit: 'minutes'
            ),
            new PlatformRule(
                'orders.cancel_window_minutes',
                PlatformRule::INT,
                5,
                ['en' => 'How long a customer can cancel an order', 'ar' => 'المدة التي يستطيع فيها العميل إلغاء الطلب'],
                [],
                0,
                10080,
                unit: 'minutes'
            ),
            new PlatformRule(
                'payouts.schedule',
                PlatformRule::CHOICE,
                'monthly',
                ['en' => 'Pay vendors', 'ar' => 'الدفع للتجار'],
                choices: ['weekly' => ['en' => 'Every week', 'ar' => 'كل أسبوع'], 'monthly' => ['en' => 'Every month', 'ar' => 'كل شهر']]
            ),
            new PlatformRule(
                'payouts.min_minor',
                PlatformRule::INT,
                0,
                ['en' => 'Smallest payout', 'ar' => 'أقل مبلغ يُدفع'],
                ['en' => 'Less than this waits for the next payout.', 'ar' => 'ما يقل عن ذلك ينتظر الدفعة التالية.'],
                0,
                unit: 'money'
            ),
            new PlatformRule(
                'customers.share_contact_on_order',
                PlatformRule::BOOL,
                true,
                ['en' => 'Vendors see the customer\'s name and number on an order', 'ar' => 'يرى التاجر اسم العميل ورقمه في الطلب'],
            ),
            new PlatformRule(
                'reviews.require_purchase',
                PlatformRule::BOOL,
                true,
                ['en' => 'Only customers who bought can review', 'ar' => 'التقييم لمن اشترى فقط'],
            ),
            new PlatformRule(
                'posts.require_approval',
                PlatformRule::BOOL,
                false,
                ['en' => 'Check posts before they show', 'ar' => 'مراجعة المنشورات قبل ظهورها'],
            ),
        ];
    }
}
