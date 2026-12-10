<?php

namespace Cascadia\StatamicConverse\Support\Drivers;

use Laravel\Converse\Drivers\Teams\TeamsDriver as ConverseTeamsDriver;

/**
 * Converse's Teams driver, with approval cards that show tool arguments
 * as statamic-converse.card_arguments says.
 */
class TeamsDriver extends ConverseTeamsDriver
{
    use ShowsCardArguments;
}
