<?php

namespace Cascadia\StatamicConverse\Http\Controllers;

use Cascadia\StatamicConverse\ChangeLog\ChangeLog;
use Cascadia\StatamicConverse\Permissions;
use Cascadia\StatamicConverse\Support\CardArguments;
use Cascadia\StatamicConverse\Support\ProviderStatus;
use Cascadia\StatamicConverse\Support\ResolvedApprovals;
use Cascadia\StatamicConverse\Usage\Caps;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Converse\Drivers\Web\ChatProps;
use Laravel\Converse\Exceptions\ConverseException;
use Laravel\Converse\Facades\Converse;
use Statamic\Facades\User;

/**
 * CP > Tools > Assistant: the site's Converse bot over the add-on's web
 * connection. Each CP user has their own thread.
 */
class AssistantController
{
    public function show(Request $request): Response
    {
        abort_unless(Permissions::canUseAssistant(User::current()), 403);

        $bot = config('statamic-converse.bot');
        $chat = null;
        $problem = null;

        if (! $bot) {
            $problem = 'No bot is set up yet. Register one in routes/bot.php and set STATAMIC_CONVERSE_BOT to its name.';
        } elseif ($missingKey = ProviderStatus::setupProblem(User::current())) {
            $problem = $missingKey;
        } else {
            try {
                $chat = Converse::chat($bot, new: $request->boolean('new'), connection: config('statamic-converse.connection'));
            } catch (ConverseException $e) {
                $problem = $e->getMessage();
            }
        }

        return Inertia::render('statamic-converse::Assistant', [
            'chat' => $chat,
            'problem' => $problem,
            'title' => __(config('statamic-converse.nav_label', 'Assistant')),
            'newChatUrl' => cp_route('converse.assistant', ['new' => 1]),
            'accountsUrl' => cp_route('converse.accounts'),
            'changesUrl' => ChangeLog::enabled() ? cp_route('converse.changes') : null,
            'usageUrl' => Caps::enabled() && Permissions::canViewUsage($statamicUser = User::current()) ? cp_route('converse.usage') : null,
            'usageLine' => $this->usageLine(User::current()),
            'diagnoseUrl' => cp_route('converse.diagnose'),
            'cardArguments' => [
                'mode' => (string) config('statamic-converse.card_arguments', 'none'),
                'tools' => CardArguments::ownTools(),
                'url' => cp_route('converse.card-arguments'),
            ],
            'resolvedApprovals' => $chat ? ResolvedApprovals::for($chat instanceof ChatProps ? $chat->threadId() : data_get($chat, 'threadId'), (string) config('statamic-converse.connection'), (string) $bot, $request->user(config('statamic.users.guards.cp'))) : [],
        ]);
    }

    /**
     * Pro: "12% of this month's limit used", when the person has a limit.
     */
    protected function usageLine(?\Statamic\Contracts\Auth\User $user): ?string
    {
        if (! Caps::enabled() || ! $user) {
            return null;
        }

        $fraction = Caps::status($user)['fraction'];

        return $fraction === null ? null : min(100, (int) floor($fraction * 100)).'% of this month\'s assistant limit used. It resets on '.Caps::resetsOn().'.';
    }
}
