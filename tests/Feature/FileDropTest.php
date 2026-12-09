<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\TestCase;
use Illuminate\Support\Facades\File;

/**
 * Drag and drop onto the CP chat. There's no JS test setup, so these read
 * the sources and the built bundle (like ApprovalRenderingTest).
 */
class FileDropTest extends TestCase
{
    private function source(string $path): string
    {
        return File::get(__DIR__.'/../../resources/js/'.$path);
    }

    public function test_the_whole_chat_is_a_drop_zone_that_attaches_like_the_paperclip(): void
    {
        $page = $this->source('pages/Assistant.vue');
        $zone = $this->source('components/converse/FileDropZone.vue');

        $this->assertMatchesRegularExpression('/<FileDropZone :composer[^>]*>[\s\S]*<ChatComposer[\s\S]*<\/FileDropZone>/', $page);
        $this->assertStringContainsString('props.composer.addFiles(files)', $zone);
        $this->assertStringContainsString('Drop files to attach them', $zone);
        $this->assertStringContainsString('pointer-events-none', $zone);
        // Light colours behind not-dark:, so Statamic's own classes can't override dark mode.
        $this->assertStringContainsString('not-dark:bg-white/85 dark:bg-gray-900/90', $zone);
        $this->assertStringContainsString('not-dark:bg-white not-dark:text-gray-700 dark:bg-gray-850 dark:text-gray-100', $zone);
        $this->assertDoesNotMatchRegularExpression('/(?<![:\w-])(bg-white|text-gray-700)\b/', $zone);
    }

    public function test_only_file_drags_count_and_leaving_child_elements_doesnt_flicker(): void
    {
        $drop = $this->source('composables/fileDrop.ts');

        $this->assertStringContainsString("includes('Files')", $drop);
        $this->assertSame(4, substr_count($drop, 'if (!hasFiles(event)) return;'));
        $this->assertStringContainsString('depth = Math.max(0, depth - 1);', $drop);
        $this->assertStringContainsString('if (depth === 0)', $drop);
    }

    public function test_the_paperclip_and_paste_are_unchanged(): void
    {
        $composer = $this->source('components/converse/ChatComposer.vue');

        $this->assertStringContainsString('props.composer.addFiles(Array.from(input.files ?? []));', $composer);
        $this->assertStringContainsString('@paste="attachPasted"', $composer);
    }

    public function test_the_built_bundle_has_the_drop_zone(): void
    {
        $manifest = json_decode(File::get(__DIR__.'/../../public/build/manifest.json'), true);
        $bundle = File::get(__DIR__.'/../../public/build/'.$manifest['resources/js/cp.js']['file']);

        $this->assertStringContainsString('Drop files to attach them', $bundle);
    }
}
