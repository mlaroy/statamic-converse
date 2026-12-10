<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\Concerns\HasListings;
use Cascadia\StatamicConverse\Tests\Concerns\RunsChats;
use Cascadia\StatamicConverse\Tests\Fixtures\TestAgent;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\ListChatFiles;
use Cascadia\StatamicConverse\Tools\UploadAttachment;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Statamic\Contracts\Auth\User as StatamicUser;

/**
 * Pro: the files the assistant can use are the ones attached in the
 * current chat, never another person's or another chat's.
 */
class ChatFilesTest extends TestCase
{
    use HasListings;
    use RunsChats;

    protected ?string $edition = 'pro';

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpListings();
        $this->setUpChats();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        $this->tearDownListings();

        parent::tearDown();
    }

    /**
     * Send an image in a control panel chat; the Converse thread it's in.
     */
    private function send(StatamicUser $user, string $filename, ?string $threadId = null): Thread
    {
        TestAgent::fake(['Nice photo.']);
        $threadId ??= $this->actingAs($user)->get(cp_route('converse.assistant'))->viewData('page')['props']['chat']['threadId'];

        Inertia::flushShared();
        $this->actingAs($user)->withHeaders(['Accept' => 'text/event-stream'])->post('/converse/test-bot/cp', [
            'threadId' => $threadId,
            'messages' => [['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => 'Here it is'],
                ['type' => 'image', 'source' => ['type' => 'data', 'value' => self::PNG, 'mimeType' => 'image/png'], 'metadata' => ['filename' => $filename]],
            ]]],
        ])->assertSuccessful();
        Inertia::flushShared();

        $model = ThreadModel::query()->get()->sole(fn (ThreadModel $thread) => str_ends_with($thread->external_id, ':'.$threadId));

        return new Thread('cp', $model->channel, $threadId, directMessage: true, bot: 'test-bot');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function files(Thread $thread): array
    {
        return json_decode(app(ThreadContext::class)->for($thread, fn () => (new ListChatFiles)->handle(new Request([]))), true)['files'];
    }

    public function test_each_person_only_sees_the_files_in_their_own_chat(): void
    {
        $pat = $this->lister('pat', ['upload assets assets']);
        $sam = $this->lister('sam', ['upload assets assets']);

        $patsChat = $this->send($pat, 'pats-porch.png');
        $samsChat = $this->send($sam, 'sams-garden.png');
        $samsFile = $this->files($samsChat)[0]['id'];

        $this->assertSame(['pats-porch.png'], array_column($this->files($patsChat), 'name'));
        $this->assertSame(['sams-garden.png'], array_column($this->files($samsChat), 'name'));

        // Sam's file id, used in Pat's chat, finds nothing.
        $result = json_decode(app(ThreadContext::class)->for($patsChat, fn () => (new UploadAttachment)->handle(new Request(['attachment_id' => $samsFile, 'container' => 'assets', 'folder' => 'listings']))), true);

        $this->assertStringContainsString("There's no file [{$samsFile}] attached in this chat", $result['error']);
        $this->assertFalse(Storage::disk('assets')->exists('listings/sams-garden.png'));
    }

    public function test_a_new_chat_doesnt_see_the_last_ones_files(): void
    {
        $pat = $this->lister('pat', ['upload assets assets']);

        $first = $this->send($pat, 'first.png');
        $second = $this->send($pat, 'second.png', (string) Str::uuid());

        $this->assertSame(['first.png'], array_column($this->files($first), 'name'));
        $this->assertSame(['second.png'], array_column($this->files($second), 'name'));
    }
}
