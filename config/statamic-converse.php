<?php

use Cascadia\StatamicConverse\Http\Middleware\CanUseConverseAssistant;
use Cascadia\StatamicConverse\Tools\CreateEntry;
use Cascadia\StatamicConverse\Tools\CreateTerm;
use Cascadia\StatamicConverse\Tools\DescribeCollection;
use Cascadia\StatamicConverse\Tools\GetEntry;
use Cascadia\StatamicConverse\Tools\GetGlobals;
use Cascadia\StatamicConverse\Tools\ImportCsv;
use Cascadia\StatamicConverse\Tools\InspectCsv;
use Cascadia\StatamicConverse\Tools\InspectPdf;
use Cascadia\StatamicConverse\Tools\ListAssetFolders;
use Cascadia\StatamicConverse\Tools\ListChatFiles;
use Cascadia\StatamicConverse\Tools\ListGlobals;
use Cascadia\StatamicConverse\Tools\ListTerms;
use Cascadia\StatamicConverse\Tools\PreviewCsvImport;
use Cascadia\StatamicConverse\Tools\PublishEntries;
use Cascadia\StatamicConverse\Tools\RenameTerm;
use Cascadia\StatamicConverse\Tools\SearchAssets;
use Cascadia\StatamicConverse\Tools\SearchEntries;
use Cascadia\StatamicConverse\Tools\TagEntries;
use Cascadia\StatamicConverse\Tools\UnpublishEntries;
use Cascadia\StatamicConverse\Tools\UpdateAsset;
use Cascadia\StatamicConverse\Tools\UpdateEntry;
use Cascadia\StatamicConverse\Tools\UpdateGlobals;
use Cascadia\StatamicConverse\Tools\UploadAttachment;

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
    | Pro edition: the content tools (create and edit entries, taxonomy terms,
    | assets and uploads from the chat, globals, and read tools that help the
    | model). Only handed out on
    | Pro. Remove any you don't want the bot to have.
    */

    'pro_tools' => [
        DescribeCollection::class,
        ListTerms::class,
        SearchAssets::class,
        ListAssetFolders::class,
        ListChatFiles::class,
        ListGlobals::class,
        GetGlobals::class,
        InspectCsv::class,
        InspectPdf::class,
        PreviewCsvImport::class,
        CreateEntry::class,
        UpdateEntry::class,
        CreateTerm::class,
        RenameTerm::class,
        TagEntries::class,
        UploadAttachment::class,
        UpdateAsset::class,
        UpdateGlobals::class,
        ImportCsv::class,
    ],

    /*
    | Pro edition: the most rows a CSV import reads. Bigger files are refused
    | with a message asking for smaller ones.
    */

    'csv_max_rows' => (int) env('STATAMIC_CONVERSE_CSV_MAX_ROWS', 500),

    /*
    | Pro edition: the largest PDF (in MB) and the most pages inspect_pdf
    | reads. Bigger files are refused with a message.
    */

    'pdf_max_mb' => (int) env('STATAMIC_CONVERSE_PDF_MAX_MB', 20),
    'pdf_max_pages' => (int) env('STATAMIC_CONVERSE_PDF_MAX_PAGES', 30),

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
    | Spending caps (Pro)
    |--------------------------------------------------------------------------
    |
    | Monthly limits, reset on the 1st (in the app's timezone). Leave a limit
    | empty for none. "tokens" counts input plus output tokens; "cost" is an
    | estimate in US dollars from the prices below. When a person (or the
    | whole site) reaches a limit, the assistant says so politely instead of
    | calling the model; answering a card that's already shown still works.
    | "roles" overrides the per-person limits by Statamic role handle (the
    | most generous of a person's roles wins; null means no limit there), and
    | "super" does the same for super users.
    |
    */

    'caps' => [
        'user_tokens' => env('STATAMIC_CONVERSE_CAP_USER_TOKENS'),
        'user_cost' => env('STATAMIC_CONVERSE_CAP_USER_COST'),
        'site_tokens' => env('STATAMIC_CONVERSE_CAP_SITE_TOKENS'),
        'site_cost' => env('STATAMIC_CONVERSE_CAP_SITE_COST'),
        'warn_at' => 0.8,
        'roles' => [
            // 'editor' => ['tokens' => 1_000_000, 'cost' => null],
            // 'admin' => ['tokens' => null, 'cost' => null],
        ],
        // 'super' => ['tokens' => null, 'cost' => null],
    ],

    /*
    |--------------------------------------------------------------------------
    | Model prices (Pro), for cost estimates
    |--------------------------------------------------------------------------
    |
    | US dollars per million tokens, matched by the start of the model name
    | (the longest match wins). cached_input is what reading from a prompt
    | cache costs, cache_write what writing to it costs. These are rough
    | list prices at the time of writing; set your own if they differ.
    |
    */

    'prices' => [
        'claude-opus' => ['input' => 5, 'output' => 25, 'cached_input' => 0.5, 'cache_write' => 6.25],
        'claude-fable' => ['input' => 5, 'output' => 25, 'cached_input' => 0.5, 'cache_write' => 6.25],
        'claude-sonnet' => ['input' => 3, 'output' => 15, 'cached_input' => 0.3, 'cache_write' => 3.75],
        'claude-haiku' => ['input' => 1, 'output' => 5, 'cached_input' => 0.1, 'cache_write' => 1.25],
        'grok-4.20-non-reasoning' => ['input' => 0.2, 'output' => 0.5, 'cached_input' => 0.05],
        'grok' => ['input' => 3, 'output' => 15, 'cached_input' => 0.75],
        'gpt-5-mini' => ['input' => 0.25, 'output' => 2, 'cached_input' => 0.025],
        'gpt-5' => ['input' => 1.25, 'output' => 10, 'cached_input' => 0.125],
        'gpt-4.1' => ['input' => 2, 'output' => 8, 'cached_input' => 0.5],
        'gpt' => ['input' => 2.5, 'output' => 10, 'cached_input' => 1.25],
        'gemini-2.5-flash' => ['input' => 0.3, 'output' => 2.5, 'cached_input' => 0.075],
        'gemini' => ['input' => 1.25, 'output' => 10, 'cached_input' => 0.31],
    ],

    /*
    |--------------------------------------------------------------------------
    | Raw HTML in Markdown fields (Pro)
    |--------------------------------------------------------------------------
    |
    | Markdown written by the assistant has raw HTML stripped and unsafe links
    | (javascript: and the like) removed, the same as Bard. Turn this on only
    | if everyone who can approve changes is trusted to check the HTML.
    |
    */

    'markdown_html' => (bool) env('STATAMIC_CONVERSE_MARKDOWN_HTML', false),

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
