<?php

namespace Tests\Feature;

use Tests\TestCase;

class SearchIndexingTest extends TestCase
{
    public function test_the_site_asks_search_engines_not_to_index_it_by_default(): void
    {
        config(['app.search_indexing' => false]);

        $this->get('/')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('<meta name="robots" content="noindex, nofollow">', false);
    }

    public function test_indexing_can_be_switched_on(): void
    {
        config(['app.search_indexing' => true]);

        $response = $this->get('/');
        $response->assertHeaderMissing('X-Robots-Tag');
        $response->assertDontSee('name="robots"', false);
    }
}
