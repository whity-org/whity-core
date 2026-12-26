<?php

declare(strict_types=1);

namespace Whity\Sdk\Documents;

/**
 * The issued documents one person may see in this workspace, and their PDFs
 * (SDK 1.284), for a plugin that keeps copies somewhere else. Get it from
 * `$ctx->documentFiles()`; declare `documentFiles` in `getServices()`.
 *
 * Every call names the person, and gives nothing until that person let your
 * plugin read their documents themself ({@see self::switchOn()}). Then it
 * answers what they would get on the Documents page: the same permission and the
 * same rules on who sees which document. Both are asked again at every call, so
 * a background job stops when they switch it off, lose access, are suspended,
 * leave or have their account switched off. A document they may not see is null,
 * exactly like one that does not exist. Reading only: nothing here changes,
 * withdraws or prints a document.
 *
 * Every PDF you read is in the activity log as your plugin's doing, for that
 * person, with the document's number and never its title or what is in it.
 */
interface DocumentFiles
{
    /** The largest PDF {@see self::pdf()} gives. */
    public const MAX_BYTES = 25 * 1024 * 1024;

    /**
     * Whether you may read this person's documents now. Ask before you read an
     * empty list as "they have none".
     */
    public function has(int $profileId): bool;

    /**
     * The person signed in to this request lets your plugin read the documents
     * they may see. Call it when they connect. There is no way to do it for
     * somebody else: a job, an AI app and an API key are refused.
     *
     * @throws DocumentsRefused
     */
    public function switchOn(\Whity\Sdk\Http\Request $request): void;

    /** End it for this person. Works for somebody who has left too. */
    public function switchOff(int $profileId): void;

    /**
     * Their documents, newest first; empty when {@see self::has()} is false.
     *
     * @param string $search part of the title; empty for all
     * @param int $limit 1 to 100
     * @return list<ReadableDocument>
     */
    public function list(int $profileId, string $search = '', int $limit = 50): array;

    /** One document, or null when there is none this person may see. */
    public function find(int $profileId, int $documentId): ?ReadableDocument;

    /**
     * The current PDF's bytes, or null when this person may not see the
     * document, it was withdrawn, or it has no PDF yet. `document.rendered` says
     * when there is one, and {@see ReadableDocument::$withdrawn} says why not.
     *
     * @throws DocumentTooLarge when it is over {@see self::MAX_BYTES}; nothing was read, and trying again won't help
     * @throws \RuntimeException when the file can't be read just now; try later
     */
    public function pdf(int $profileId, int $documentId): ?string;
}
