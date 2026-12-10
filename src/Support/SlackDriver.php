<?php

namespace Cascadia\StatamicConverse\Support;

use Laravel\Converse\ApprovalTool;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Drivers\Slack\SlackDriver as ConverseSlackDriver;

/**
 * Converse's Slack driver with two changes:
 *
 * - approval cards show the arguments of the add-on's own write tools as
 *   statamic-converse.card_arguments says (none by default; the reason
 *   already says what changes), see CardArguments;
 * - a button click from a direct message is marked as a direct message:
 *
 * Converse 1.1 builds a button's Action without that flag (Slack's message
 * events get it, its block_actions don't), so a run resumed by Approve or
 * Reject in a DM looked like it came from a channel. The add-on then
 * refused to act (it only acts in direct messages), and Converse offered
 * its channel-only tools, so the tool list differed from the turn that
 * showed the card and Anthropic refused the reply's signed thinking.
 * Remove that part once Converse marks these actions itself.
 */
class SlackDriver extends ConverseSlackDriver
{
    /**
     * @return array<int, Fields|Text>
     */
    protected function approvalToolDetails(ApprovalTool $tool): array
    {
        return parent::approvalToolDetails(CardArguments::for($tool));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Action>
     */
    protected function actionEvents(array $payload): iterable
    {
        $directMessage = static::isDirectMessageChannel($payload);

        foreach (parent::actionEvents($payload) as $action) {
            if ($directMessage && ! $action->isDirectMessage()) {
                (fn () => $this->isDirectMessage = true)->call($action);
            }

            yield $action;
        }
    }

    /**
     * Slack sends block_actions from a DM with the channel named
     * "directmessage"; DM channel ids start with "D".
     *
     * @param  array<string, mixed>  $payload
     */
    public static function isDirectMessageChannel(array $payload): bool
    {
        $id = (string) ($payload['channel']['id'] ?? $payload['container']['channel_id'] ?? '');

        return ($payload['channel']['name'] ?? null) === 'directmessage' || str_starts_with($id, 'D');
    }
}
