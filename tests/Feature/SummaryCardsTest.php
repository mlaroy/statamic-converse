<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Approvals\ApprovalList;
use Cascadia\StatamicConverse\Support\ApprovalText;
use Cascadia\StatamicConverse\Support\Edition;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\PublishEntries;
use Cascadia\StatamicConverse\Tools\UnpublishEntries;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Drivers\Concerns\RendersApprovalCards;
use Laravel\Converse\Drivers\Slack\BlockKitRenderer;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;

/**
 * Pro: a big batch gets a summary card instead of one line per entry, on
 * the CP chat and on Slack. Small batches, and free sites, keep the list.
 */
class SummaryCardsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Collection::make('listings')->title('Listings')->routes('/listings/{slug}')->save();
    }

    private function pro(): void
    {
        config(['statamic.editions.addons.'.Edition::PACKAGE => 'pro']);
    }

    /**
     * @return list<string>
     */
    private function listings(int $count, string $title = 'Listing', bool $published = false): array
    {
        return collect(range(1, $count))->map(function (int $i) use ($title, $published) {
            $this->entry('listings', "listing-{$i}", published: $published, data: ['title' => "{$title} {$i}"]);

            return "listings-listing-{$i}";
        })->all();
    }

    private function reason(array $entries, bool $publish = true): string
    {
        $user = $this->staff('super', super: true);
        $tool = $publish ? new PublishEntries : new UnpublishEntries;

        return $this->as($user, fn () => $tool->shouldRequestApproval(new Request(['entries' => $entries]))->reason);
    }

    /**
     * Render the card the way Converse's Slack driver does.
     */
    private function slack(string $reason, array $entries): array
    {
        $driver = new class
        {
            use RendersApprovalCards;

            public function card(Approval $approval): Card
            {
                return $this->approvalCard($approval);
            }
        };

        return BlockKitRenderer::render($driver->card(new Approval('token', [new ApprovalTool('call-1', 'publish_entries', ['entries' => $entries], $reason)])));
    }

    public function test_free_sites_keep_one_line_per_entry_however_many(): void
    {
        $reason = $this->reason($this->listings(15));

        $this->assertStringStartsWith("Publish 15 entries on the live website:\n• Listing 1 [listings] (draft → published)", $reason);
        $this->assertSame(16, substr_count($reason, "\n") + 1);
        $this->assertStringNotContainsString('more', $reason);
    }

    public function test_small_batches_on_pro_keep_the_same_card_as_free(): void
    {
        $entries = $this->listings(10);
        $free = $this->reason($entries);

        $this->pro();

        $this->assertSame($free, $this->reason($entries));
    }

    public function test_a_big_batch_on_pro_is_summarised(): void
    {
        $this->pro();
        $entries = $this->listings(40);
        Entry::find('listings-listing-3')->published(true)->save();

        $reason = $this->reason($entries);

        $this->assertStringStartsWith("Publish 40 entries in Listings on the live website.\n39 go from draft to published, 1 is already published.", $reason);
        $this->assertStringContainsString("Including:\n• Listing 1 [listings] (draft → published)", $reason);
        $this->assertStringContainsString('• Listing 5 [listings]', $reason);
        $this->assertStringNotContainsString('• Listing 6 [listings]', $reason);
        $this->assertStringContainsString('…and 35 more.', $reason);
    }

    public function test_a_summary_only_points_to_the_details_when_they_list_every_entry(): void
    {
        $this->pro();
        $entries = $this->listings(40);

        // "none" (the default) hides the details; "readable" names only 10.
        foreach (['none', 'readable'] as $mode) {
            config(['statamic-converse.card_arguments' => $mode]);

            $this->assertStringNotContainsString('request details', $this->reason($entries), $mode);
            $this->assertStringEndsWith('…and 35 more.', $this->reason($entries), $mode);
        }

        config(['statamic-converse.card_arguments' => 'raw']);
        $this->assertStringEndsWith('Every entry is listed in full in the request details.', $this->reason($entries));
    }

    public function test_a_summary_lists_refused_items_first(): void
    {
        // Publishing is all or nothing (a refused entry means no card), but
        // partial plans that build a summary put refused items first.
        $this->pro();
        $list = ApprovalList::make('Tag', 'with Waterfront')->heading('Tag 12 entries:');

        foreach (range(1, 11) as $i) {
            $list->add("• Listing {$i} [listings] (adds Waterfront)", 'change', 'Listings');
        }

        $list->add('• no-such-entry (not found; will be refused)', 'refused');
        $reason = $list->render(['change' => ['gets it', 'get it'], 'refused' => 'will be refused']);

        $this->assertStringContainsString("11 get it, 1 will be refused.\n\nWill be refused:\n• no-such-entry (not found; will be refused)\n\nThe rest include:", $reason);
    }

    public function test_the_summary_names_the_collections(): void
    {
        $this->pro();
        $this->entry('pages', 'about', published: false);
        $this->entry('articles', 'news', published: false);

        $two = $this->reason([...$this->listings(11), 'pages-about']);
        $three = $this->reason([...Entry::query()->where('collection', 'listings')->get()->map->id()->all(), 'pages-about', 'articles-news']);

        $this->assertStringStartsWith('Publish 12 entries in Listings and Pages on the live website.', $two);
        $this->assertStringStartsWith('Publish 13 entries in 3 collections on the live website.', $three);
    }

    public function test_unpublishing_gets_the_same_summary(): void
    {
        $this->pro();

        $reason = $this->reason($this->listings(12, published: true), publish: false);

        $this->assertStringStartsWith("Unpublish 12 entries in Listings on the live website.\n12 go from published to draft.", $reason);
    }

    public function test_pro_allows_bigger_batches_than_free(): void
    {
        $entries = $this->listings(101);
        $user = $this->staff('super', super: true);
        $publish = fn (array $entries) => json_decode($this->as($user, fn () => (new PublishEntries)->handle(new Request(['entries' => $entries]))), true);

        $this->assertStringStartsWith('At most 20 entries at a time.', $publish(array_slice($entries, 0, 21))['error']);

        $this->pro();

        $this->assertStringStartsWith('At most 100 entries at a time.', $publish($entries)['error']);
        $this->assertCount(100, $publish(array_slice($entries, 0, 100))['published']);
    }

    public function test_a_summary_fits_on_a_slack_card_even_with_long_titles(): void
    {
        $this->pro();
        $entries = $this->listings(100, str_repeat('A very long listing title ', 6));

        $reason = $this->reason($entries);
        $blocks = $this->slack($reason, $entries)['blocks'];

        $this->assertLessThanOrEqual(ApprovalList::MAX_LENGTH, mb_strlen($reason));
        $this->assertStringContainsString('more.', $reason);
        // The whole summary reaches the card's Reason field.
        $this->assertSame("*Reason*\n".$reason, collect($blocks)->firstWhere('type', 'section')['fields'][1]['text']);
    }

    public function test_a_long_free_list_is_shortened_by_the_same_length_rule(): void
    {
        // Free sites don't get a summary; ApprovalText (0.1.3) shortens the list instead.
        $lines = ApprovalList::make('Publish')->heading('Publish 20 entries on the live website:');

        foreach (range(1, 20) as $i) {
            $lines->add('• '.str_repeat('Long title ', 10)."{$i} [listings] (draft → published)", 'change', 'Listings');
        }

        $reason = ApprovalText::fit($lines->render());

        $this->assertSame(ApprovalList::MAX_LENGTH, ApprovalText::LIMIT);
        $this->assertLessThanOrEqual(ApprovalList::MAX_LENGTH, mb_strlen($reason));
        $this->assertNotEmpty($this->slack($reason, [])['blocks']);
    }
}
