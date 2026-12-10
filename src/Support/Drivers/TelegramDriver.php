<?php

namespace Cascadia\StatamicConverse\Support\Drivers;

use Laravel\Converse\Drivers\Telegram\TelegramDriver as ConverseTelegramDriver;

/**
 * Converse's Telegram driver, with approval cards that show tool arguments
 * as statamic-converse.card_arguments says.
 */
class TelegramDriver extends ConverseTelegramDriver
{
    use ShowsCardArguments;
}
