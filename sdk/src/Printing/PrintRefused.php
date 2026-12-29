<?php

declare(strict_types=1);

namespace Whity\Sdk\Printing;

use Whity\Sdk\SdkException;

/**
 * Nothing was printed, and `$reason` says why (SDK 1.291). A newer host may
 * give a reason that is not listed here.
 */
final class PrintRefused extends \RuntimeException implements SdkException
{
    /** Printing is turned off in this workspace. */
    public const OFF = 'printing_off';
    /** Nobody who may print here asked: not a signed-in person, and not your plugin's own job. */
    public const NOT_THEM = 'not_a_person';
    /** They may not print here. */
    public const NO_PERMISSION = 'no_permission';
    /** No printer for this that both your plugin and they may use. An admin can allow one in Settings › Printers. */
    public const NO_PRINTER = 'no_printer';
    /** More than one printer fits: let the person choose from {@see Printing::printers()}. */
    public const CHOOSE = 'choose_printer';
    /** This key was used for something else. */
    public const KEY_REUSED = 'key_reused';
    /** The key is too short, too long or has a space in it. */
    public const BAD_KEY = 'bad_key';
    public const TOO_MANY_COPIES = 'too_many_copies';
    /** What is on it can't be printed; the message says what. */
    public const BAD_CONTENT = 'bad_content';
    /** The labels are not the size this printer is set up for. Nothing is scaled. */
    public const WRONG_LABEL_SIZE = 'wrong_label_size';
    /** Part of a label is where this printer can't print. */
    public const OUTSIDE_PRINT_AREA = 'outside_print_area';
    /** Too many prints wait for this printer. */
    public const LINE_FULL = 'line_full';
    /** Too many prints by this person in a minute. */
    public const TOO_FAST = 'too_fast';
    /** The part of Whity that draws receipts isn't answering. Trying again later with the same key is safe. */
    public const UNAVAILABLE = 'unavailable';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
