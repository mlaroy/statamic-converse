<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\Fixtures\RenameEntry;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\PublishEntries;
use Cascadia\StatamicConverse\Tools\UnpublishEntries;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Tools\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;

/**
 * The safety layer: approval always, runs as the user with their CP
 * permissions, saves updated_by, respects revisions.
 */
class WriteToolsTest extends TestCase
{
    /**
     * @return array<string, array{class-string}>
     */
    public static function writeTools(): array
    {
        return [
            'publish' => [PublishEntries::class],
            'unpublish' => [UnpublishEntries::class],
            'a site tool' => [RenameEntry::class],
        ];
    }

    #[DataProvider('writeTools')]
    public function test_write_tools_always_need_approval_even_if_told_not_to(string $class): void
    {
        $this->entry('pages', 'about', published: $class !== PublishEntries::class);
        $user = $this->staff('super', super: true);
        $request = new Request(['entries' => ['about'], 'entry' => 'about', 'title' => 'x']);

        $this->as($user, function () use ($class, $request) {
            $this->assertInstanceOf(Approval::class, (new $class)->shouldRequestApproval($request));
            $this->assertInstanceOf(Approval::class, (new $class)->withoutApproval()->shouldRequestApproval($request));
        });
    }

    public function test_the_approval_reason_names_each_entry_and_the_change(): void
    {
        $this->entry('pages', 'about', published: false);
        $this->entry('pages', 'contact', published: true);
        $user = $this->staff('super', super: true);

        $reason = $this->as($user, fn () => (new PublishEntries)
            ->shouldRequestApproval(new Request(['entries' => ['about', 'contact']]))->reason);

        $this->assertStringContainsString('Publish 2 entries', $reason);
        $this->assertStringContainsString('About [pages] (draft → published)', $reason);
        $this->assertStringContainsString('Contact [pages] (already published)', $reason);
    }

    public function test_publishing_saves_as_the_user_with_updated_by(): void
    {
        $this->entry('pages', 'about', published: false);
        $user = $this->staff('editor', ['access cp', 'use converse assistant', 'view pages entries', 'edit pages entries', 'publish pages entries']);

        $result = $this->as($user, fn () => json_decode((new PublishEntries)->handle(new Request(['entries' => ['about']])), true));

        $this->assertSame('About', $result['published'][0]['title']);
        $this->assertTrue(Entry::find('pages-about')->published());
        $this->assertSame('editor', Entry::find('pages-about')->get('updated_by'));
    }

    public function test_unpublishing_takes_an_entry_off_the_site_without_deleting_it(): void
    {
        $this->entry('pages', 'about');
        $user = $this->staff('super', super: true);

        $result = $this->as($user, fn () => json_decode((new UnpublishEntries)->handle(new Request(['entries' => ['/about']])), true));

        $this->assertCount(1, $result['unpublished']);
        $this->assertFalse(Entry::find('pages-about')->published());
        $this->assertSame('super', Entry::find('pages-about')->get('updated_by'));
    }

    public function test_a_user_who_cant_publish_in_the_cp_is_refused_and_nothing_changes(): void
    {
        $this->entry('pages', 'about', published: false);
        $user = $this->staff('editor', ['access cp', 'use converse assistant', 'view pages entries', 'edit pages entries']);

        $result = $this->as($user, fn () => json_decode((new PublishEntries)->handle(new Request(['entries' => ['about']])), true));

        $this->assertStringContainsString("doesn't have permission to publish", $result['error']);
        $this->assertFalse(Entry::find('pages-about')->published());
    }

    public function test_a_batch_is_all_or_nothing(): void
    {
        $this->entry('pages', 'about', published: false);
        $this->entry('articles', 'news', published: false);
        $user = $this->staff('editor', ['access cp', 'use converse assistant', 'view pages entries', 'edit pages entries', 'publish pages entries', 'view articles entries']);

        $result = $this->as($user, fn () => json_decode((new PublishEntries)->handle(new Request(['entries' => ['about', 'news']])), true));

        $this->assertStringContainsString('Nothing was changed', $result['error']);
        $this->assertFalse(Entry::find('pages-about')->published());
    }

    public function test_a_user_without_the_assistant_permission_is_refused(): void
    {
        $this->entry('pages', 'about', published: false);
        $user = $this->staff('editor', ['access cp', 'view pages entries', 'edit pages entries', 'publish pages entries']);

        $result = $this->as($user, fn () => json_decode((new PublishEntries)->handle(new Request(['entries' => ['about']])), true));

        $this->assertStringContainsString('use converse assistant', $result['error']);
        $this->assertFalse(Entry::find('pages-about')->published());
    }

    public function test_writes_are_refused_outside_a_conversation_and_from_unlinked_chat_accounts(): void
    {
        $this->entry('pages', 'about', published: false);
        $user = $this->staff('super', super: true);
        $request = new Request(['entries' => ['about']]);

        $noThread = json_decode((new PublishEntries)->handle($request), true);
        $fromSlack = $this->as($user, fn () => json_decode((new PublishEntries)->handle($request), true), connection: 'slack');

        $this->assertStringContainsString('Nothing was changed', $noThread['error']);
        $this->assertStringContainsString('slack', $fromSlack['error']);
        $this->assertFalse(Entry::find('pages-about')->published());
    }

    public function test_collections_with_revisions_are_refused_by_default(): void
    {
        config(['statamic.revisions.enabled' => true]);
        Collection::find('pages')->revisionsEnabled(true)->save();
        $this->entry('pages', 'about', published: false);
        $user = $this->staff('super', super: true);

        $publish = $this->as($user, fn () => json_decode((new PublishEntries)->handle(new Request(['entries' => ['about']])), true));
        $rename = $this->as($user, fn () => json_decode((new RenameEntry)->handle(new Request(['entry' => 'about', 'title' => 'New'])), true));

        $this->assertStringContainsString('uses revisions', $publish['error']);
        $this->assertStringContainsString('uses revisions', $rename['error']);
        $this->assertSame('About', Entry::find('pages-about')->get('title'));
    }

    public function test_with_working_copies_allowed_a_change_is_saved_for_review_not_live(): void
    {
        config(['statamic.revisions.enabled' => true, 'statamic.revisions.path' => sys_get_temp_dir().'/statamic-converse-revisions', 'statamic-converse.revisions' => 'working_copy']);
        Collection::find('pages')->revisionsEnabled(true)->save();
        $this->entry('pages', 'about');
        $user = $this->staff('super', super: true);

        $rename = $this->as($user, fn () => json_decode((new RenameEntry)->handle(new Request(['entry' => 'about', 'title' => 'New'])), true));
        $publish = $this->as($user, fn () => json_decode((new UnpublishEntries)->handle(new Request(['entries' => ['about']])), true));

        // The live entry isn't saved (no updated_by); the change waits in the working copy.
        $this->assertSame('working_copy', $rename['saved_as']);
        $this->assertNull(Entry::find('pages-about')->get('updated_by'));
        $this->assertTrue(Entry::find('pages-about')->hasWorkingCopy());
        $this->assertSame('New', Entry::find('pages-about')->workingCopy()->attributes()['data']['title']);
        $this->assertStringContainsString('uses revisions', $publish['error']);
    }

    public function test_a_reference_that_matches_more_than_one_entry_is_refused(): void
    {
        $this->entry('pages', 'news', published: false);
        $this->entry('articles', 'news', published: false);
        $user = $this->staff('super', super: true);

        $approval = $this->as($user, fn () => (new PublishEntries)->shouldRequestApproval(new Request(['entries' => ['news']])));
        $result = $this->as($user, fn () => json_decode((new PublishEntries)->handle(new Request(['entries' => ['news']])), true));
        $byId = $this->as($user, fn () => json_decode((new PublishEntries)->handle(new Request(['entries' => ['articles-news']])), true));

        $this->assertNull($approval);
        $this->assertStringContainsString('matches 2 entries', $result['error']);
        $this->assertStringContainsString('News [pages] id pages-news', $result['error']);
        $this->assertStringContainsString('News [articles] id articles-news', $result['error']);
        $this->assertStringContainsString('Nothing was changed', $result['error']);
        $this->assertFalse(Entry::find('pages-news')->published());
        $this->assertSame('articles-news', $byId['published'][0]['id']);
        $this->assertTrue(Entry::find('articles-news')->published());
    }

    public function test_a_change_that_would_be_refused_gets_no_card_and_tells_the_model_why(): void
    {
        $this->entry('pages', 'about', published: false);
        $user = $this->staff('super', super: true);
        $request = new Request(['entries' => ['about', 'missing']], 'call-refused');

        $approval = $this->as($user, fn () => (new PublishEntries)->shouldRequestApproval($request));
        $result = $this->as($user, fn () => json_decode((new PublishEntries)->handle($request), true));

        $this->assertNull($approval);
        $this->assertStringContainsString('No entry matches [missing]', $result['error']);
        $this->assertFalse(Entry::find('pages-about')->published());
    }
}
