<?php

declare(strict_types=1);

namespace Whity\Sdk\Chat;

/**
 * A {@see ChatListSource} that can ask first about a file (SDK 1.250,
 * WHIT-1794): one your plugin made and that a private person should perhaps
 * not have yet, attached by a slip of the hand.
 *
 * Core calls it when somebody on the staff side attaches a file to a group of
 * the list, or to a private chat with one of its people. Your sentence shows
 * under the file, with "Attach anyway" and "Remove", and nothing is sent
 * before one of them is pressed. **It asks and never refuses.** Private people
 * are not asked: the sentence would tell them what the file is.
 *
 * It is a help, not a guard. A file that was changed in any way, or is a
 * picture of the first, has another checksum.
 */
interface ChatListFileQuestion extends ChatListSource
{
    /**
     * What to ask before this file goes to the people on this list, or null
     * for nothing, which is nearly always the answer.
     *
     * Called while the person waits, so answer from your own table by the
     * checksum. If it throws, or answers something else than this, the file is
     * attached without a question and the failure is logged.
     *
     * @param string $id     the list's id, as in {@see ChatListSource::list()}
     * @param string $sha256 of the file's bytes, 64 lowercase hexadecimal digits
     * @return array{en: string, ar: string}|null up to 300 characters each
     */
    public function askBeforeAttaching(string $id, string $sha256): ?array;
}
