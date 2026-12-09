<?php

namespace Cascadia\StatamicConverse\Support;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Smalot\PdfParser\XObject\Image;
use Throwable;

/**
 * Pro: a PDF attached in the chat, read on the server with smalot/pdfparser
 * (pure PHP, no system tools needed): its text page by page, and its
 * embedded images.
 *
 * Images: JPEG images (DCTDecode, what most brochures and photos use) are
 * taken out as they are stored. Other kinds of embedded images are listed
 * but can't be taken out; pages aren't rendered as pictures, since that
 * would need a system tool like Ghostscript.
 */
class PdfFile
{
    /**
     * @param  list<string>  $pages  Text per page.
     * @param  list<array{number: int, page: int, width: int, height: int, extractable: bool, contents: ?string}>  $images
     */
    public function __construct(
        public readonly array $pages,
        public readonly array $images,
    ) {}

    /**
     * @throws PdfException
     */
    public static function parse(string $contents): self
    {
        $maxBytes = (int) config('statamic-converse.pdf_max_mb', 20) * 1024 * 1024;

        if (strlen($contents) > $maxBytes) {
            throw new PdfException('it\'s larger than '.config('statamic-converse.pdf_max_mb', 20).' MB');
        }

        if (! str_starts_with(ltrim(substr($contents, 0, 1024)), '%PDF')) {
            throw new PdfException('it isn\'t a PDF');
        }

        try {
            $config = new Config;
            $config->setRetainImageContent(true);
            $config->setDecodeMemoryLimit(64 * 1024 * 1024);
            $document = (new Parser([], $config))->parseContent($contents);
            $pdfPages = $document->getPages();
        } catch (Throwable $e) {
            throw new PdfException(str_contains(strtolower($e->getMessage()), 'secured') ? 'it\'s password protected' : 'it couldn\'t be read');
        }

        $maxPages = (int) config('statamic-converse.pdf_max_pages', 30);

        if (count($pdfPages) > $maxPages) {
            throw new PdfException('it has '.count($pdfPages)." pages, and up to {$maxPages} are supported");
        }

        $pages = [];
        $images = [];
        $seen = [];

        foreach (array_values($pdfPages) as $index => $page) {
            $pages[] = trim(rescue(fn () => (string) $page->getText(), '', report: false));

            foreach (rescue(fn () => $page->getXObjects(), [], report: false) as $object) {
                if (! $object instanceof Image || isset($seen[spl_object_id($object)])) {
                    continue;
                }

                $seen[spl_object_id($object)] = true;
                $details = rescue(fn () => $object->getDetails(), [], report: false);
                $filter = (array) ($details['Filter'] ?? []);
                $jpeg = in_array('DCTDecode', $filter, true) && count($filter) === 1;
                $raw = $jpeg ? rescue(fn () => (string) $object->getContent(), null, report: false) : null;

                $images[] = [
                    'number' => count($images) + 1,
                    'page' => $index + 1,
                    'width' => (int) ($details['Width'] ?? 0),
                    'height' => (int) ($details['Height'] ?? 0),
                    'extractable' => $raw !== null && str_starts_with($raw, "\xFF\xD8"),
                    'contents' => $raw !== null && str_starts_with($raw, "\xFF\xD8") ? $raw : null,
                ];
            }
        }

        return new self($pages, $images);
    }

    public function text(): string
    {
        return trim(implode("\n\n", $this->pages));
    }
}
