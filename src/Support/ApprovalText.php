<?php

namespace Cascadia\StatamicConverse\Support;

/**
 * Keeps an approval reason short enough for every chat app.
 *
 * Slack refuses a card whose text is over 2000 characters, so the card never
 * arrives. A long batch (many entries with long titles) can pass that, so the
 * bullet list is shortened to fit and ends with "…and N more". The lines
 * before and after the list are kept whole.
 */
class ApprovalText
{
    public const LIMIT = 1900;

    public static function fit(string $text, int $limit = self::LIMIT): string
    {
        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        $lines = explode("\n", $text);
        $bullets = array_keys(array_filter($lines, fn (string $line): bool => str_starts_with($line, '• ')));

        if ($bullets === []) {
            return mb_substr($text, 0, $limit - 1).'…';
        }

        $head = array_slice($lines, 0, $bullets[0]);
        $list = array_slice($lines, $bullets[0], end($bullets) - $bullets[0] + 1);
        $tail = array_slice($lines, end($bullets) + 1);

        $fixed = mb_strlen(implode("\n", [...$head, ...$tail])) + 2;
        $kept = [];
        $used = 0;

        foreach ($list as $index => $line) {
            $remaining = count($list) - $index - 1;
            $more = $remaining > 0 ? mb_strlen("\n• …and {$remaining} more") : 0;

            if ($fixed + $used + mb_strlen($line) + 1 + $more > $limit) {
                // A long line (one long value) is cut rather than dropped
                // when there's still good room for it.
                $room = $limit - $fixed - $used - 1 - $more - 40;

                if ($room >= 300) {
                    $cut = mb_strlen($line) - $room;
                    $kept[] = mb_substr($line, 0, $room)."… (+{$cut} more characters)";
                    $used += $room + 40;
                }

                break;
            }

            $kept[] = $line;
            $used += mb_strlen($line) + 1;
        }

        $dropped = count($list) - count($kept);

        if ($dropped > 0) {
            $kept[] = "• …and {$dropped} more";
        }

        $result = implode("\n", [...$head, ...$kept, ...$tail]);

        return mb_strlen($result) <= $limit ? $result : mb_substr($result, 0, $limit - 1).'…';
    }
}
