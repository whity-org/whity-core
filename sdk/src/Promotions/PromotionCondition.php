<?php

declare(strict_types=1);

namespace Whity\Sdk\Promotions;

/**
 * Something more a promotion can ask for, such as "only for members" (SDK
 * 1.197, WHIT-1520). A workspace ticks it on the promotion.
 */
interface PromotionCondition
{
    /** `<your plugin's slug>.<name>`, such as `loyalty.members`. Kept on promotions: never change it. */
    public function key(): string;

    /** @return array{en: string, ar: string} what people tick, such as "Only for members" */
    public function label(): array;

    /** Whether this basket may have it. Pure: it is asked each time a basket is priced. One that throws doesn't hold. */
    public function holds(Promotion $promotion, Basket $basket): bool;
}
