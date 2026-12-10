<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\Fixtures\TestAgent;
use Cascadia\StatamicConverse\Tests\TestCase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Attachment;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Facades\Converse;

/**
 * Slack sends some files (PDFs) from files.slack.com on to a signed
 * slack-files.com address; the add-on's Slack driver follows that safely.
 */
class SlackDownloadsTest extends TestCase
{
    private const PRIVATE = 'https://files.slack.com/files-pri/T023V10T755-F0CQS05ERAT/lighthouse-point-brochure.pdf';

    private function download(): string
    {
        config(['converse.connections.slack' => ['driver' => 'slack', 'bot_token' => 'xoxb-test', 'signing_secret' => 'secret']]);
        Converse::agent('assistant', TestAgent::class)->connections(['slack']);
        $attachment = new Attachment(AttachmentType::Document, 'application/pdf', 'lighthouse-point-brochure.pdf', 6759, 'F0CQS05ERAT', self::PRIVATE);

        return app(ConverseManager::class)->instance('slack')->downloadAttachment($attachment, 1_000_000, 10);
    }

    public function test_a_redirect_to_slacks_signed_file_host_is_followed_without_the_token(): void
    {
        Http::fake([
            'files.slack.com/*' => Http::response('<html>moved</html>', 302, ['Location' => 'https://slack-files.com/files-pri-safe/T023V10T755-F0CQS05ERAT/lighthouse-point-brochure.pdf?c=signed', 'Content-Type' => 'text/html']),
            'slack-files.com/*' => Http::response('%PDF-1.4 bytes', 200, ['Content-Type' => 'application/pdf']),
        ]);

        $this->assertSame('%PDF-1.4 bytes', $this->download());

        Http::assertSent(fn (HttpRequest $request) => str_starts_with($request->url(), 'https://files.slack.com/') && $request->hasHeader('Authorization', 'Bearer xoxb-test'));
        Http::assertSent(fn (HttpRequest $request) => str_starts_with($request->url(), 'https://slack-files.com/') && ! $request->hasHeader('Authorization'));
    }

    public function test_a_redirect_anywhere_else_is_refused(): void
    {
        Http::fake([
            'files.slack.com/*' => Http::response('', 302, ['Location' => 'https://evil.example/steal']),
            '*' => Http::response('nope', 200),
        ]);

        $this->expectException(AttachmentException::class);
        $this->expectExceptionMessage("isn't one of its own");

        try {
            $this->download();
        } finally {
            Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), 'evil.example'));
        }
    }

    public function test_endless_redirects_stop(): void
    {
        Http::fake([
            '*' => Http::response('', 302, ['Location' => 'https://slack-files.com/again']),
        ]);

        $this->expectException(AttachmentException::class);
        $this->expectExceptionMessage('too many times');

        $this->download();
    }
}
