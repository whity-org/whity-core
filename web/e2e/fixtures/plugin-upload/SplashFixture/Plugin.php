<?php

declare(strict_types=1);

namespace SplashFixture;

use Whity\Sdk\Contribute\PluginSplashesInterface;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\Splash\Splash;

/** Browser-test fixture (splash.spec.ts): a plugin that brings one ready-made splash screen, and nothing else. */
final class Plugin implements PluginInterface, PluginSplashesInterface
{
    public function getName(): string
    {
        return 'SplashFixture';
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getRoutes(): array
    {
        return [];
    }

    public function getPermissions(): array
    {
        return [];
    }

    public function getHooks(): array
    {
        return [];
    }

    public function getMigrations(): array
    {
        return [];
    }

    public function getSplashes(): array
    {
        return [new Splash(
            id: 'exams-are-here',
            heading: ['en' => 'Exams are here', 'ar' => 'الاختبارات وصلت'],
            text: ['en' => 'Make your first exam in five minutes.', 'ar' => 'أنشئ أول اختبار في خمس دقائق.'],
            button: ['en' => 'Make an exam', 'ar' => 'إنشاء اختبار'],
            pictureText: ['en' => 'Hills under the sun', 'ar' => 'تلال تحت الشمس'],
            link: '/dashboard',
            picture: __DIR__ . '/pictures/hills.png',
        )];
    }
}
