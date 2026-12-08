<?php

use Cascadia\StatamicConverse\Http\Middleware\CanUseConverseAssistant;
use Cascadia\StatamicConverse\Tools\GetEntry;
use Cascadia\StatamicConverse\Tools\PublishEntries;
use Cascadia\StatamicConverse\Tools\SearchEntries;
use Cascadia\StatamicConverse\Tools\UnpublishEntries;

return [

    /*
    |--------------------------------------------------------------------------
    | Bot
    |--------------------------------------------------------------------------
    |
    | The Converse bot the control panel chat talks to: the name you gave it
    | with Converse::agent('name', YourAgent::class) in routes/bot.php.
    |
    */

    'bot' => env('STATAMIC_CONVERSE_BOT'),

    /*
    |--------------------------------------------------------------------------
    | Control panel connection
    |--------------------------------------------------------------------------
    |
    | The Converse web connection the CP chat uses. The add-on defines it for
    | you (driver "web") and always puts it behind these middleware, so only
    | signed-in users with the "use converse assistant" permission reach it.
    | Add this connection to your bot: ->connections(['cp', 'slack']).
    |
    */

    'connection' => env('STATAMIC_CONVERSE_CONNECTION', 'cp'),

    'middleware' => ['web', 'auth', CanUseConverseAssistant::class],

    /*
    |--------------------------------------------------------------------------
    | Navigation
    |--------------------------------------------------------------------------
    */

    'nav_label' => 'Assistant',

    /*
    |--------------------------------------------------------------------------
    | Tools
    |--------------------------------------------------------------------------
    |
    | The tools app(ToolRegistry::class)->tools() hands to your agent. Other
    | packages (tool packs) add theirs from their service providers, so you
    | don't need to list them here. Remove any you don't want the bot to have.
    |
    */

    'tools' => [
        SearchEntries::class,
        GetEntry::class,
        PublishEntries::class,
        UnpublishEntries::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Revisions
    |--------------------------------------------------------------------------
    |
    | What write tools do with entries in collections that use revisions.
    | "refuse": nothing changes; the user is told to make it in the CP.
    | "working_copy": field changes are saved as a working copy for review.
    | Publishing and unpublishing are always refused on these collections.
    |
    */

    'revisions' => 'refuse',

    /*
    |--------------------------------------------------------------------------
    | Migrations
    |--------------------------------------------------------------------------
    |
    | Load the Laravel AI SDK and Converse migrations (and this add-on's own)
    | automatically. Turn this off if you publish and manage them yourself.
    |
    */

    'migrations' => true,

];
