<?php

declare(strict_types=1);

namespace Whity\Core\Ai;

/**
 * Server-sent events from a streamed answer, however the bytes were split
 * (WHIT-1631). Feed it chunks; it gives back each event once it is complete.
 */
final class SseReader
{
    private string $buffer = '';

    /** @return list<array{event: string, data: string}> */
    public function feed(string $chunk): array
    {
        $this->buffer .= str_replace("\r\n", "\n", $chunk);
        $events = [];
        while (($end = strpos($this->buffer, "\n\n")) !== false) {
            $block = substr($this->buffer, 0, $end);
            $this->buffer = substr($this->buffer, $end + 2);
            $event = 'message';
            $data = [];
            foreach (explode("\n", $block) as $line) {
                if ($line === '' || str_starts_with($line, ':')) {
                    continue;
                }
                $colon = strpos($line, ':');
                $field = $colon === false ? $line : substr($line, 0, $colon);
                $value = $colon === false ? '' : ltrim(substr($line, $colon + 1), ' ');
                if ($field === 'event') {
                    $event = $value;
                } elseif ($field === 'data') {
                    $data[] = $value;
                }
            }
            if ($data !== []) {
                $events[] = ['event' => $event, 'data' => implode("\n", $data)];
            }
        }

        return $events;
    }
}
