<?php

declare(strict_types=1);

namespace Whity\Sdk\Printing;

use Whity\Sdk\Http\Request;

/**
 * Receipts and labels on the workspace's own printers (SDK 1.291). Get it from
 * `$ctx->printing()`; declare `printing` in `getServices()`.
 *
 *     $receipt = Receipt::make()
 *         ->title('Example Bakery')
 *         ->pair('2 × Bread', '$3.00')
 *         ->line()
 *         ->total('Total', '$3.00');
 *     $print = $ctx->printing()->receipt($request, $receipt, 'sale-1042');
 *
 * You say what it is for, a receipt or a label, and what is on it. You never
 * name a computer or an address, and there is no way to send a printer's own
 * commands. An admin decides in Settings › Printers which printers your plugin
 * may use; until then there is none.
 *
 * WHO PRINTS. `$request` is the request of the person who pressed Print. It
 * prints with that person's rights: they must be allowed to print, and have a
 * role the printer was given to. An AI app and an API key are refused. In a job
 * pass null, inside {@see \Whity\Sdk\Jobs\PluginActor::act()}: it prints with
 * the rights of your plugin's own role, which must hold `printers:print` and be
 * chosen for the printer. All of it is asked again when the computer takes the
 * print, so a right taken away meanwhile stops it.
 *
 * THE KEY is your name for this one print, such as `sale-1042`. The same key
 * never prints twice in a workspace, whoever asks and however often: you get the
 * print it already made. Whity remembers a key until 30 days after its print
 * ended, and always while it can still print; after that it is a new one. When
 * somebody else asked for it, you hear its state and nothing more. With
 * anything else on it, another number of copies or another printer it is
 * refused.
 *
 * A KEY IS USED UP WHATEVER BECAME OF ITS PRINT, also when that failed, expired
 * or was cancelled. Asking again with it prints nothing: you get the old answer,
 * with {@see PrintStatus::$already} true. When somebody presses "Print again",
 * use a new key, such as `sale-1042-again-1`. After {@see PrintStatus::UNKNOWN}
 * it may be on paper already, so ask the person to look at the printer first.
 * Only a call that threw {@see PrintRefused} made no print and leaves a new key
 * unused.
 *
 * "Sent" means that the printer took it. Printers rarely say whether paper came
 * out, so neither does Whity.
 */
interface Printing
{
    public const RECEIPT = 'receipt';
    public const LABEL = 'label';

    /**
     * The printers this print could go to, by the name an admin gave them.
     * Ask only when you want the person to choose; with one printer there is
     * nothing to choose.
     *
     * @param self::RECEIPT|self::LABEL $purpose
     * @return list<PrinterChoice> empty when they can't print this here
     */
    public function printers(?Request $request, string $purpose): array;

    /**
     * Print a receipt on an 80 mm roll.
     *
     * @param string   $key     8 to 100 letters, digits or signs, without spaces
     * @param int|null $printer {@see PrinterChoice::$id} the person chose; null when there is only one
     * @throws PrintRefused
     */
    public function receipt(?Request $request, Receipt $receipt, string $key, int $copies = 1, ?int $printer = null): PrintStatus;

    /**
     * Print labels, all of one size: the size the printer is set up for. The
     * printer's limit on copies counts every label that comes out.
     *
     * @param list<Label> $labels 1 to 100 different ones
     * @param string      $key     8 to 100 letters, digits or signs, without spaces
     * @param int         $copies  of each
     * @param int|null    $printer {@see PrinterChoice::$id} the person chose; null when there is only one
     * @throws PrintRefused
     */
    public function labels(?Request $request, array $labels, string $key, int $copies = 1, ?int $printer = null): PrintStatus;

    /**
     * How one of your plugin's prints is going, for the person who asks; in a
     * job null, as above. For a print somebody else asked for it is the state
     * and nothing more.
     *
     * @return PrintStatus|null null when there is none with this key (any more), or they may not print here
     */
    public function status(?Request $request, string $key): ?PrintStatus;
}
