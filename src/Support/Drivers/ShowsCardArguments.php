<?php

namespace Cascadia\StatamicConverse\Support\Drivers;

use Cascadia\StatamicConverse\Support\CardArguments;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Text;

/**
 * Chat app approval cards show a tool's arguments as
 * statamic-converse.card_arguments says (see CardArguments).
 */
trait ShowsCardArguments
{
    /**
     * @return array<int, Fields|Text>
     */
    protected function approvalToolDetails(ApprovalTool $tool): array
    {
        return parent::approvalToolDetails(CardArguments::for($tool));
    }
}
