<?php

declare(strict_types=1);

namespace Whity\Core\Notification;

/**
 * The default {@see NotificationRenderer}: it renders the caller-supplied
 * subject/body verbatim, substituting `{{key}}` (or `{{ key }}`) tokens with
 * scalar values from the notification's `data` bag. An unknown token is left
 * untouched (so a typo is visible, not silently blanked).
 *
 * Values filled into the inline HTML body are HTML-escaped, so `data` can never
 * inject markup there; the HTML template itself is trusted caller markup. The
 * subject and plain-text body are filled verbatim (they are not HTML). This
 * matches {@see DatabaseNotificationRenderer}.
 *
 * This is the zero-config baseline so the dispatcher works before the full
 * per-type/channel/locale templating engine (a later task) is wired in — that
 * engine implements the same interface and replaces this one.
 */
final class PassthroughRenderer implements NotificationRenderer
{
    /**
     * The passthrough renderer ignores $tenantId (it has no per-tenant storage).
     *
     * @param array{subject?: string, body?: string, bodyHtml?: string|null, data?: array<string, mixed>} $context
     */
    public function render(int $tenantId, string $type, string $channel, ?string $locale, array $context): RenderedNotification
    {
        $data = $context['data'] ?? [];
        $bodyHtml = $context['bodyHtml'] ?? null;

        return new RenderedNotification(
            self::interpolate((string) ($context['subject'] ?? ''), $data, false),
            self::interpolate((string) ($context['body'] ?? ''), $data, false),
            $bodyHtml !== null ? self::interpolate((string) $bodyHtml, $data, true) : null,
        );
    }

    /**
     * Replace `{{ key }}` tokens with scalar values from $data; unknown tokens
     * are left verbatim. In HTML mode each value is HTML-escaped.
     *
     * @param array<string, mixed> $data
     */
    private static function interpolate(string $template, array $data, bool $escapeHtml): string
    {
        if ($template === '' || !str_contains($template, '{{')) {
            return $template;
        }

        return (string) preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/',
            static function (array $m) use ($data, $escapeHtml): string {
                $value = $data[$m[1]] ?? null;
                if (!is_scalar($value)) {
                    return $m[0];
                }
                $string = (string) $value;

                return $escapeHtml ? htmlspecialchars($string, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : $string;
            },
            $template
        );
    }
}
