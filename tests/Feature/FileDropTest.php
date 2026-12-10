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
    }

    public function test_the_built_bundle_has_the_drop_zone(): void
    {
        $manifest = json_decode(File::get(__DIR__.'/../../public/build/manifest.json'), true);
        $bundle = File::get(__DIR__.'/../../public/build/'.$manifest['resources/js/cp.js']['file']);

        $this->assertStringContainsString('Drop files to attach them', $bundle);
    }
}
