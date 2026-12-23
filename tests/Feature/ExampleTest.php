<?php

namespace Tests\Feature;

use Tests\Support\PanelTestCase;

class ExampleTest extends PanelTestCase
{
    public function test_the_panel_asks_visitors_to_sign_in(): void
    {
        $this->user(true);

        $this->followingRedirects()->get('/')->assertOk()->assertSee('name="password"', false);
    }
}
