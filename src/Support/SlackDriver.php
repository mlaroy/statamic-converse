<?php

namespace Cascadia\StatamicConverse\Support;

use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Drivers\Slack\SlackDriver as ConverseSlackDriver;
use Laravel\Converse\Exceptions\AttachmentException;

/**
 * Converse's Slack driver with three changes:
 *
 * - files Slack serves through a redirect (it sends some, PDFs for
 *   example, from files.slack.com on to a signed slack-files.com address)
 *   are downloaded: at most two hops, only to Slack's own file hosts, and
 *   the bot token only ever goes to Slack hosts that ask for it;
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
    /** Hosts a Slack file download may be redirected to. */
    public const REDIRECT_HOSTS = ['files.slack.com', 'slack-files.com', '*.slack-files.com', '*.slack-edge.com'];

    public const MAX_REDIRECTS = 2;

    public function downloadAttachment(Attachment $attachment, int $maxBytes, int $timeout): string
    {
        try {
            return parent::downloadAttachment($attachment, $maxBytes, $timeout);
        } catch (AttachmentException $e) {
            if (! preg_match('/status \[30[12378]\]/', $e->getMessage())) {
                throw $e;
            }
        }

        $downloader = $this->downloader();
        $url = (string) $attachment->url();

        for ($hop = 1; $hop <= self::MAX_REDIRECTS; $hop++) {
            $location = (string) Http::withHeaders($this->headersFor($url))->withoutRedirecting()->timeout(max(1, $timeout))->get($url)->header('Location');
            $next = $location === '' ? '' : (string) UriResolver::resolve(Utils::uriFor($url), Utils::uriFor($location));

            if ($next === '' || ! $downloader->trusted($next, self::REDIRECT_HOSTS)) {
                throw new AttachmentException('Slack sent the file on to a host that isn\'t one of its own, so it wasn\'t downloaded.');
            }

            try {
                $response = $downloader->request($next, $this->headersFor($next), $maxBytes, $timeout);
            } catch (AttachmentException $e) {
                if (preg_match('/status \[30[12378]\]/', $e->getMessage())) {
                    $url = $next;

                    continue;
                }

                throw $e;
            }

            if (Str::contains(Str::lower((string) $response->header('Content-Type')), 'text/html')) {
                throw new AttachmentException('Slack returned a sign-in page instead of file bytes. Add the [files:read] scope and reinstall the app.');
            }

            return $downloader->read($response, $maxBytes);
        }

        throw new AttachmentException('Slack redirected the file too many times, so it wasn\'t downloaded.');
    }

    /**
     * The bot token only for Slack's own API file host; signed file
     * addresses carry their own access.
     *
     * @return array<string, string>
     */
    protected function headersFor(string $url): array
    {
        return $this->downloader()->trusted($url, static::FILE_HOSTS) ? ['Authorization' => 'Bearer '.$this->token('bot_token')] : [];
    }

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
