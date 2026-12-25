<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Core\Form\FormDraftReminders;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;

/**
 * "Stop reminders about this form", from the reminder email (WHIT-1762). No sign-in:
 * the long random token in the link was sent to one person, and this is all it does.
 */
final class FormRemindersApiHandler
{
    public function __construct(private readonly PDO $db, private readonly SharedStoreInterface $store)
    {
    }

    /** @param array<string, string> $params */
    public function stop(Request $request, array $params): Response
    {
        try {
            $ip = ClientIp::fromRequest($request);
            $limited = $ip === null || $ip === '' ? null : RateLimits::formReminderStopPerAddress()->take($this->store, 'form-reminder:stop:ip:' . ClientIp::countingKey($ip));
            if ($limited !== null) {
                return $limited;
            }
            $language = FormDraftReminders::stop($this->db, (string) ($params['token'] ?? ''));

            return $language === null
                ? Response::error('This link is not valid any more.', 404)
                : Response::json(['data' => ['stopped' => true, 'language' => $language === '' ? null : $language]]);
        } catch (\Exception $e) {
            ScrubbedErrorLog::failure('[FormRemindersApiHandler] stop failed', $e);

            return Response::error('Something went wrong. Please try again.', 500);
        }
    }
}
