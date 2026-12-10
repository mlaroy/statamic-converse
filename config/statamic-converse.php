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
    | AI provider
    |--------------------------------------------------------------------------
    |
    | The laravel/ai provider the example agent uses (anthropic, openai,
    | gemini, ...). Leave it empty to use laravel/ai's own default, which is
    | "openai". Set it when you use another provider, e.g. anthropic.
    |
    */

    'provider' => env('STATAMIC_CONVERSE_PROVIDER'),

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
    | Chat app channels
    |--------------------------------------------------------------------------
    |
    | On Slack, Telegram and other chat apps the tools only run in direct
    | messages. In a channel, messages from several people can end up in one
    | turn, so someone could get the bot to act with another person's
    | account. Turn this on only if you trust everyone in those channels.
    | The control panel chat and the terminal aren't affected.
    |
    */

    'channels' => (bool) env('STATAMIC_CONVERSE_CHANNELS', false),

    /*
    |--------------------------------------------------------------------------
    | Navigation
    |--------------------------------------------------------------------------
    |
    | The label and icon of the control panel item under Tools. The icon is
    | any name from Statamic's icon set.
    |
    */

    'nav_label' => env('STATAMIC_CONVERSE_NAV_LABEL', 'Assistant'),

    'nav_icon' => env('STATAMIC_CONVERSE_NAV_ICON', 'ai-chat-spark'),

    /*
    |--------------------------------------------------------------------------
    | Search index
    |--------------------------------------------------------------------------
    |
    | Optional. A Statamic search index (config/statamic/search.php) that
    | search_entries uses for text searches, so it can match page content and
    | not only titles. Leave it empty to match titles and slugs. Results are
    | still limited to collections the person can view.
    |
    */

    'search_index' => env('STATAMIC_CONVERSE_SEARCH_INDEX'),

    /*
    | Let the add-on define that index for you (the installer turns this on
    | when you choose "create a new index"). It's only used when the site
    | doesn't already define an index with that name in its own search config.
    | Collections: handles separated by commas, or * for all of them.
    */

    'create_search_index' => (bool) env('STATAMIC_CONVERSE_CREATE_INDEX', false),

    'search_index_collections' => env('STATAMIC_CONVERSE_INDEX_COLLECTIONS', '*'),

    'search_index_fields' => env('STATAMIC_CONVERSE_INDEX_FIELDS', 'title,content'),

    'search_index_drafts' => (bool) env('STATAMIC_CONVERSE_INDEX_DRAFTS', true),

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
    | Arguments on chat app approval cards
    |--------------------------------------------------------------------------
    |
    | What approval cards show under the reason for the add-on's own write
    | tools, in Slack, Teams, Telegram and the control panel's Details:
    | "none" (the reason already says exactly what changes), "readable" (a
    | short version, entries by title), or "raw" (the tool's arguments as
    | sent, with entry ids). A site's own tools always show their arguments.
    |
    */

    'card_arguments' => env('STATAMIC_CONVERSE_CARD_ARGUMENTS', 'none'),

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
