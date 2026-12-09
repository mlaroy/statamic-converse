<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Support\ApprovalText;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\PublishEntries;
use Laravel\Ai\Tools\Request;

/**
 * Slack refuses approval text over 2000 characters, and the card never
 * arrives. A full batch of entries with long titles must still fit.
 */
class ApprovalLengthTest extends TestCase
{
    public function test_a_short_reason_is_left_alone(): void
    {
        $text = "Publish 2 entries on the live website:\n• About (draft → published)\n• Contact (draft → published)";

        $this->assertSame($text, ApprovalText::fit($text));
    }

    public function test_a_long_list_is_shortened_with_a_count_of_the_rest(): void
    {
        $bullets = collect(range(1, 20))->map(fn (int $i): string => '• '.str_repeat('Long title ', 15)."{$i} (draft → published)");
        $text = "Publish 20 entries on the live website:\n".$bullets->implode("\n")."\n\nA closing note that must survive.";

        $fitted = ApprovalText::fit($text);

        $this->assertLessThanOrEqual(ApprovalText::LIMIT, mb_strlen($fitted));
        $this->assertStringStartsWith("Publish 20 entries on the live website:\n• Long title", $fitted);
        $this->assertStringEndsWith("\n\nA closing note that must survive.", $fitted);
        $this->assertMatchesRegularExpression('/• …and (\d+) more\n/', $fitted);

        preg_match('/• …and (\d+) more/', $fitted, $match);
        $shown = substr_count($fitted, '(draft → published)');
        $this->assertSame(20, $shown + (int) $match[1]);
    }

    public function test_text_without_a_list_is_cut_to_the_limit(): void
    {
        $fitted = ApprovalText::fit(str_repeat('a', 2500));

        $this->assertSame(ApprovalText::LIMIT, mb_strlen($fitted));
        $this->assertStringEndsWith('…', $fitted);
    }

    public function test_a_full_batch_of_long_titles_fits_on_a_slack_card(): void
    {
        $references = [];

        foreach (range(1, PublishEntries::MAX_BATCH) as $i) {
            $this->entry('pages', "page-{$i}", published: false, data: ['title' => str_repeat('A very long page title ', 6).$i]);
            $references[] = "page-{$i}";
        }

        $user = $this->staff('super', super: true);

        $reason = $this->as($user, fn () => (new PublishEntries)
            ->shouldRequestApproval(new Request(['entries' => $references]))->reason);

        $this->assertLessThanOrEqual(ApprovalText::LIMIT, mb_strlen($reason));
        $this->assertStringStartsWith('Publish '.PublishEntries::MAX_BATCH.' entries on the live website:', $reason);
        $this->assertStringContainsString('more', $reason);
    }

    public function test_a_long_single_line_is_cut_rather_than_dropped(): void
    {
        $fitted = ApprovalText::fit("Change 1 field:\n• Summary: ".str_repeat('x', 3000));

        $this->assertLessThanOrEqual(ApprovalText::LIMIT, mb_strlen($fitted));
        $this->assertStringContainsString('• Summary: xxx', $fitted);
        $this->assertStringContainsString('more characters)', $fitted);
    }
}
