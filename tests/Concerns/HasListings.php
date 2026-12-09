<?php

namespace Cascadia\StatamicConverse\Tests\Concerns;

use Cascadia\StatamicConverse\Support\Edition;
use Illuminate\Support\Facades\File;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;

/**
 * A "listings" collection with a real blueprint (simple fields, a Bard
 * field and a tags field) and a "tags" taxonomy, for the Pro content tools.
 */
trait HasListings
{
    protected string $blueprints;

    protected function setUpListings(): void
    {
        config(['statamic.editions.addons.'.Edition::PACKAGE => 'pro']);

        $this->blueprints = sys_get_temp_dir().'/statamic-converse-blueprints-'.uniqid();
        File::ensureDirectoryExists($this->blueprints.'/collections/listings');
        File::put($this->blueprints.'/collections/listings/listing.yaml', <<<'YAML'
title: Listing
tabs:
  main:
    sections:
      -
        fields:
          - { handle: title, field: { type: text, required: true, display: Title } }
          - { handle: price, field: { type: integer, required: true, display: Price } }
          - { handle: summary, field: { type: textarea, display: Summary } }
          - { handle: featured, field: { type: toggle, display: Featured } }
          - { handle: status, field: { type: select, display: Status, options: { for_sale: 'For sale', sold: Sold } } }
          - { handle: open_house, field: { type: date, display: 'Open house' } }
          - { handle: body, field: { type: bard, display: Body } }
          - { handle: tags, field: { type: terms, taxonomies: [tags], display: Tags } }
  sidebar:
    sections:
      -
        fields:
          - { handle: slug, field: { type: slug, display: Slug } }
YAML);
        Blueprint::setDirectory($this->blueprints);

        Taxonomy::make('tags')->title('Tags')->save();
        Taxonomy::make('regions')->title('Regions')->save();
        Collection::make('listings')->title('Listings')->routes('/listings/{slug}')->taxonomies(['tags'])->save();

        foreach (['Waterfront', 'Downtown'] as $title) {
            $term = Term::make()->taxonomy('tags')->in('default')->data(['title' => $title]);
            $term->term()->slug(strtolower($title));
            $term->save();
        }
    }

    protected function tearDownListings(): void
    {
        File::deleteDirectory($this->blueprints);
    }

    protected function listing(string $slug, array $data = [], bool $published = true)
    {
        return $this->entry('listings', $slug, $published, ['price' => 100000, ...$data]);
    }

    protected function lister(string $id = 'lister', array $extra = [])
    {
        return $this->staff($id, ['access cp', 'use converse assistant', 'view listings entries', 'edit listings entries', 'create listings entries', 'view tags terms', ...$extra]);
    }
}
