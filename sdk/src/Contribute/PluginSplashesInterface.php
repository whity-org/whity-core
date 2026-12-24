<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

use Whity\Sdk\Splash\Splash;

/**
 * Bring ready-made splash screens (SDK 1.254, WHIT-1805).
 *
 * They are offered when somebody makes a splash screen in Settings, where the
 * plugin is on. Starting from one makes a draft that belongs to the workspace:
 * nobody sees it until a person publishes it, and a later version of the plugin
 * never changes it.
 *
 * The host checks each one when the plugin loads, drops one with problems and
 * writes the reasons to the log; the plugin keeps loading.
 *
 * ```php
 * public function getSplashes(): array
 * {
 *     return [new Splash(
 *         id: 'exams-are-here',
 *         heading: ['en' => 'Exams are here', 'ar' => 'الاختبارات وصلت'],
 *         text: ['en' => 'Make your first exam in five minutes.', 'ar' => 'أنشئ أول اختبار في خمس دقائق.'],
 *         button: ['en' => 'Make an exam', 'ar' => 'إنشاء اختبار'],
 *         pictureText: ['en' => 'A student at a desk', 'ar' => 'طالب أمام مكتب'],
 *         link: '/admin/x/learnco-exams',
 *         picture: __DIR__ . '/pictures/exams.png',
 *     )];
 * }
 * ```
 *
 * For a question or a tour of the plugin's own after sign-in, use
 * `useAfterSignIn()` in its web extension instead.
 */
interface PluginSplashesInterface
{
    /** @return list<Splash> */
    public function getSplashes(): array;
}
