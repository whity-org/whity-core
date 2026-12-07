<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

/**
 * Questions a plugin adds to a platform's sign-up (SDK 1.198, WHIT-1519, design
 * section 45 §4.5), after the platform's own form. The owner reads the answers
 * on the application, and a listener on `platform.vendor.approving` can refuse a
 * vendor over them.
 *
 * ```php
 * public function getPlatformSignupQuestions(): array
 * {
 *     return [new PlatformField('licence_number', PlatformField::TEXT,
 *         ['en' => 'Your licence number', 'ar' => 'رقم رخصتك'], required: true)];
 * }
 * ```
 *
 * The answer is kept as `<your plugin>.licence_number`. At most 10 questions. A
 * platform asks them while your plugin is on in its owner's workspace.
 */
interface PlatformSignupInterface
{
    public const MAX_QUESTIONS = 10;

    /** @return list<\Whity\Sdk\Platform\PlatformField> */
    public function getPlatformSignupQuestions(): array;
}
