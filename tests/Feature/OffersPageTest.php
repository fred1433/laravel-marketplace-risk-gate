<?php

namespace Tests\Feature;

use Tests\TestCase;

class OffersPageTest extends TestCase
{
    public function test_the_offers_page_lists_the_sample_catalog_with_its_floor_column(): void
    {
        $this->get('/offers')
            ->assertOk()
            ->assertSee('Floor price')
            ->assertSee('HR-CJK-NVY-M');
    }
}
