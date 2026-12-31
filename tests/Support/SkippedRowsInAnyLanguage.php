<?php

declare(strict_types=1);

namespace Tests\Support;

use Whity\Core\Import\ImportKinds;
use Whity\Core\Import\SkippedRowWords;
use Whity\Core\i18n\Language;
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\i18n\LanguageRepositoryInterface;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\i18n\Translation;
use Whity\Core\i18n\TranslationRepositoryInterface;
use Whity\Core\Tenant\StaticTenantContextAdapter;

/** The words of the file of skipped rows, read from the committed catalogues (#3480). */
trait SkippedRowsInAnyLanguage
{
    private static function skippedRowWords(string $language, ImportKinds $kinds): SkippedRowWords
    {
        $at = '2026-12-31 00:00:00';
        $languages = self::createStub(LanguageRepositoryInterface::class);
        $languages->method('findAll')->willReturn([
            'en' => new Language(1, 'en', 'English', true, $at, $at),
            'ar' => new Language(2, 'ar', 'العربية', true, $at, $at),
        ]);
        $rows = [1 => [], 2 => []];
        foreach ([1 => 'admin', 2 => 'ar/admin'] as $id => $file) {
            $catalogue = json_decode((string) file_get_contents(dirname(__DIR__, 2) . "/database/i18n/{$file}.json"), true);
            foreach ($catalogue['keys'] as $key => $text) {
                $rows[$id]['admin'][$key] = new Translation(1, $id, 'admin', $key, $text, null, $at, $at);
            }
        }
        $translations = self::createStub(TranslationRepositoryInterface::class);
        $translations->method('findAllSystemDefaults')->willReturnCallback(static fn (int $id): array => $rows[$id] ?? []);

        return new SkippedRowWords(
            (new ServerLabels(new LanguageRegistry($languages, $translations, new StaticTenantContextAdapter())))->in($language),
            $kinds,
            static fn (): string => 'Whity'
        );
    }
}
