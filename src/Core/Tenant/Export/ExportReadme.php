<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Export;

/** The README of an export, in English and then Arabic (WHIT-1367). */
final class ExportReadme
{
    private const WORDS = [
        'en' => [
            'title' => 'Everything in %s',
            'made' => 'Made on %s.',
            'incomplete' => 'THIS COPY IS NOT COMPLETE. See "Missing" below.',
            'holds' => 'What is here',
            'parts' => [
                'tables' => 'Contacts, bookings, quotes, invoices, items and the books, to open in a spreadsheet.',
                'data' => 'Every record, one per line, in JSON. The ids link them to each other. people.jsonl says who is who.',
                'files' => 'Files people added. list.csv says which record each belongs to.',
                'documents' => 'Issued documents, exactly as they were issued.',
                'plugins' => 'What each plugin keeps.',
                'manifest.json' => 'How many records of each kind there are, and the checksum of each file.',
            ],
            'left' => 'Left out',
            'always' => [
                'Passwords, keys, tokens and other secrets.',
                'Work in progress: unsent messages and forms, sign-ins, delivery attempts.',
                'What people keep to themselves: notifications, saved signatures, their own display choices.',
                "The payment provider's references.",
            ],
            'count' => '%2$s: %1$d.',
            'missing' => 'Missing',
            'missing_files' => '%d files could not be read. They are marked "missing" in files/list.csv.',
            'missing_plugin' => '%s: its data is not included.',
        ],
        'ar' => [
            'title' => 'كل ما في %s',
            'made' => 'أُعدت في %s.',
            'incomplete' => 'هذه النسخة غير كاملة. انظر «الناقص» أدناه.',
            'holds' => 'المحتويات',
            'parts' => [
                'tables' => 'جهات الاتصال والحجوزات وعروض الأسعار والفواتير والأصناف والدفاتر، لتفتحها في برنامج جداول.',
                'data' => 'كل السجلات بصيغة JSON، سجل في كل سطر، وتربطها أرقامها ببعضها. ويوضح people.jsonl من هو كل شخص.',
                'files' => 'الملفات التي أضافها الناس. ويوضح list.csv إلى أي سجل ينتمي كل ملف.',
                'documents' => 'المستندات الصادرة كما صدرت تمامًا.',
                'plugins' => 'ما تحفظه كل إضافة.',
                'manifest.json' => 'عدد السجلات من كل نوع، وبصمة كل ملف للتحقق منه.',
            ],
            'left' => 'ما لم يُضمَّن',
            'always' => [
                'كلمات المرور والمفاتيح والرموز وسائر الأسرار.',
                'ما لم يكتمل: الرسائل والنماذج غير المرسلة، وجلسات الدخول، ومحاولات التسليم.',
                'ما يخص كل شخص وحده: الإشعارات والتواقيع المحفوظة وخيارات العرض.',
                'أرقام العمليات لدى مزود الدفع.',
            ],
            'count' => '%2$s: %1$d.',
            'missing' => 'الناقص',
            'missing_files' => 'تعذرت قراءة %d من الملفات، وحالتها "missing" في files/list.csv.',
            'missing_plugin' => '%s: بياناتها غير مضمنة.',
        ],
    ];

    /**
     * @param list<array{count: int, en: string, ar: string}> $leftOut
     * @param list<array{en: string, ar: string}>             $pluginNotes
     */
    public static function text(string $workspace, string $madeAt, array $leftOut, ExportResult $result, array $pluginNotes): string
    {
        $out = [];
        foreach (['en', 'ar'] as $language) {
            $w = self::WORDS[$language];
            $out[] = sprintf($w['title'], $workspace);
            $out[] = sprintf($w['made'], $madeAt);
            if (!$result->isComplete()) {
                $out[] = $w['incomplete'];
            }
            array_push($out, '', $w['holds'], '');
            foreach ($w['parts'] as $name => $what) {
                $out[] = '- ' . $name . ($name === 'manifest.json' ? '' : '/') . ': ' . $what;
            }
            array_push($out, '', $w['left'], '');
            foreach ($w['always'] as $line) {
                $out[] = '- ' . $line;
            }
            foreach ($leftOut as $row) {
                $out[] = '- ' . sprintf($w['count'], $row['count'], $row[$language]);
            }
            foreach ($pluginNotes as $note) {
                $out[] = '- ' . $note[$language];
            }
            if (!$result->isComplete()) {
                array_push($out, '', $w['missing'], '');
                if ($result->missingFiles !== []) {
                    $out[] = '- ' . sprintf($w['missing_files'], count($result->missingFiles));
                }
                foreach ($result->missingPlugins as $plugin) {
                    $out[] = '- ' . sprintf($w['missing_plugin'], $plugin);
                }
            }
            $out[] = '';
            if ($language === 'en') {
                array_push($out, str_repeat('-', 60), '');
            }
        }

        // Windows line ends: Notepad on an older PC shows the rest as one line.
        return implode("\r\n", $out);
    }
}
