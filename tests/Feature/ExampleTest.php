<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_homepage_shows_both_application_forms(): void
    {
        $this->get('/')->assertOk()->assertSeeInOrder([
            'id="application-form"',
            'maxlength="80"',
            'id="partner-form"',
            'maxlength="80"',
            'name="activity_type"',
            'maxlength="120"',
        ], false);
    }
}
