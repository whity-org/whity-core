<?php

/**
 * Aldermoor Advocates, an invented brand: formal, serif and ruled, like
 * letter paper. Written with the PHP builder.
 *
 *   php examples/skins/aldermoor/skin.php
 */

declare(strict_types=1);

use Whity\Sdk\Skin\Skin;

require __DIR__ . '/../../../vendor/autoload.php';

Skin::make('sample.aldermoor', 'Aldermoor Advocates', 'ألدرمور للمحاماة')
    ->colour('#5b1a2a')
    ->productName('Aldermoor Advocates', 'ألدرمور للمحاماة')
    ->theme([
        'colour' => ['scheme' => 'calm', 'neutral' => 'warm', 'seeds' => ['highlight' => '#a77f35'], 'overrides' => ['dark' => ['primary' => '#a8465a', 'primary-foreground' => '#ffffff']]],
        'type' => ['family' => 'naskh'],
        'shape' => ['preset' => 'square'],
        'density' => 'standard',
        'elevation' => ['style' => 'outline'],
    ])
    ->typography(body: ['latin' => 'source-sans-3', 'arabic' => 'noto-naskh-arabic'], heading: ['latin' => 'noto-serif', 'arabic' => 'noto-naskh-arabic'])
    ->components(button: 'ruled', card: 'ruled', table: 'ledger', field: 'underlined', navigation: 'bar')
    ->shell(layout: 'sidebar', tone: 'ink')
    ->menu(['*'], [
        ['id' => 'dashboard', 'label' => ['en' => 'Chambers', 'ar' => 'المكتب']],
        ['id' => 'contacts', 'label' => ['en' => 'Clients', 'ar' => 'الموكلون']],
        ['id' => 'document-library', 'label' => ['en' => 'Deeds and papers', 'ar' => 'العقود والأوراق']],
        ['id' => 'calendar', 'label' => ['en' => 'Hearings', 'ar' => 'الجلسات']],
    ])
    ->signIn(layout: 'letterhead')
    ->emptyArt('assets/empty.svg')
    ->word('admin:contacts.title', 'Clients', 'الموكلون')
    ->word('admin:contacts.new', 'New client', 'موكل جديد')
    ->word('admin:contacts.empty.title', 'No clients yet', 'لا يوجد موكلون بعد')
    ->word('admin:contacts.kind.customer', 'Client', 'موكل')
    ->word('admin:contacts.tab.customers', 'Clients', 'الموكلون')
    ->word('admin:contacts.description', 'Everyone we act for', 'كل من نمثلهم')
    ->save(__DIR__);
