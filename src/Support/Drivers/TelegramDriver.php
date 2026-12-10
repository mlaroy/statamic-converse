<?php

namespace Cascadia\StatamicConverse\Support\Drivers;

use Laravel\Converse\ApprovalTool;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Drivers\Telegram\TelegramDriver as ConverseTelegramDriver;

/**
 * Converse's Telegram driver with two changes to approval cards:
 *
 * - tool arguments show as statamic-converse.card_arguments says;
 * - a reason over several lines (a list of changes) goes below the table,
 *   one paragraph per line, because Telegram runs a table cell's lines
 *   together into one paragraph.
 */
class TelegramDriver extends ConverseTelegramDriver
{
    use ShowsCardArguments {
        approvalToolDetails as cardArgumentDetails;
    }

    /**
     * @return array<int, Fields|Text>
     */
    protected function approvalToolDetails(ApprovalTool $tool): array
    {
        $details = $this->cardArgumentDetails($tool);
        $reason = (string) $tool->reason();

        if (! str_contains($reason, "\n")) {
            return $details;
        }

        $label = __('Reason');
        $lines = collect(preg_split('/\R/', $reason))
            ->map(fn (string $line): string => trim($line))
            ->filter(fn (string $line): bool => $line !== '')
            ->map(fn (string $line): Text => Text::make($line));

        $result = [];
        $moved = false;

        foreach ($details as $block) {
            if ($moved || ! $block instanceof Fields || ! $block->children()->contains(fn (Field $field): bool => $field->label() === $label)) {
                $result[] = $block;

                continue;
            }

            $rest = $block->children()->reject(fn (Field $field): bool => $field->label() === $label);

            if ($rest->isNotEmpty()) {
                $result[] = Fields::make(...$rest->values()->all());
            }

            array_push($result, ...$lines->all());
            $moved = true;
        }

        return $result;
    }
}
