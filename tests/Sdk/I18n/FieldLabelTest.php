<?php

declare(strict_types=1);

namespace Tests\Sdk\I18n;

use PHPUnit\Framework\TestCase;
use Whity\Sdk\I18n\FieldLabel;
use Whity\Sdk\I18n\LocalizedText;

/**
 * WHIT-1985: the names of columns and fields. The web screens read the marker
 * and its shape directly, so these values are a published contract.
 */
final class FieldLabelTest extends TestCase
{
    public function testALabelIsAddedToAProperty(): void
    {
        self::assertSame(
            ['type' => 'boolean', 'x-whity-label' => ['ar' => 'منشور', 'en' => 'Published']],
            ['type' => 'boolean'] + FieldLabel::of('Published', 'منشور')
        );
        self::assertSame(['x-whity-label' => ['en' => 'Published']], FieldLabel::of('Published'));
    }

    public function testATranslatablePropertyCanHaveOneToo(): void
    {
        $property = LocalizedText::schema() + FieldLabel::of('Term', 'المصطلح');

        self::assertTrue(LocalizedText::isSchema($property));
        self::assertSame('المصطلح', FieldLabel::resolve($property, 'ar-JO'));
    }

    public function testTheReadersLanguageThenTheOtherOne(): void
    {
        self::assertSame('Published', FieldLabel::resolve(FieldLabel::of('Published', 'منشور'), 'en'));
        self::assertSame('Published', FieldLabel::resolve(FieldLabel::of('Published'), 'ar'));
        self::assertSame('Code', FieldLabel::resolve(['x-whity-label' => 'Code'], 'ar'));
    }

    public function testNoUsableLabelIsNull(): void
    {
        foreach ([[], ['x-whity-label' => ' '], ['x-whity-label' => ['en' => '']], ['x-whity-label' => 7]] as $property) {
            self::assertNull(FieldLabel::resolve($property, 'en'));
        }
    }

    public function testABlankNameIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        FieldLabel::of('Published', ' ');
    }
}
