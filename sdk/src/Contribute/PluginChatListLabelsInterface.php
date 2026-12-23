<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

/**
 * A plugin's own words for its private chats (SDK 1.247, WHIT-1745, design
 * section 51), beside {@see PluginChatListsInterface}.
 *
 * Whity calls them "Private chats" and "People you can write to". A plugin
 * whose people know each other by other names says so here:
 *
 * ```php
 * public function getChatListLabels(): array
 * {
 *     return [
 *         'section' => ['en' => 'Class chats', 'ar' => 'محادثات الصفوف'],
 *         'people' => ['en' => 'Your coaches', 'ar' => 'مدربوك'],
 *     ];
 * }
 * ```
 *
 * Give one or both, each in English and Arabic, up to 40 characters. Labels
 * that aren't so are left out with a logged reason, and the plugin keeps
 * loading. Where two plugins with lists are on in one workspace and don't say
 * the same, Whity's own words show. Settings, roles and reports always use
 * Whity's words, because they are for every plugin's lists together.
 */
interface PluginChatListLabelsInterface
{
    /**
     * @return array{section?: array{en: string, ar: string}, people?: array{en: string, ar: string}}
     *     `section`: the heading over the chats in the staff's Chat;
     *     `people`: the heading over the staff a private person can write to
     */
    public function getChatListLabels(): array;
}
