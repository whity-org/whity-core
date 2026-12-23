<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

/**
 * Numbers about deleted or planned chats could not be written to the audit log
 * (WHIT-1747), so nothing more is planned or deleted that night, in any
 * workspace.
 */
final class NotInTheAuditLog extends \RuntimeException
{
}
