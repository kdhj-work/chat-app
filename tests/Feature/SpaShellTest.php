<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Every non-API URL serves the React app, so deep links and page reloads work. */
class SpaShellTest extends TestCase
{
    public function test_app_urls_return_the_single_page_shell(): void
    {
        $this->withoutVite();

        foreach (['/', '/login', '/signup', '/rooms', '/rooms/42', '/some/unknown/page'] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertHeader('Content-Type', 'text/html; charset=utf-8')
                ->assertSee('<div id="root"></div>', escape: false);
        }
    }

    public function test_unknown_api_urls_answer_with_json_404_not_the_app(): void
    {
        foreach (['/api/nope', '/api/rooms/1/unknown', '/api'] as $url) {
            $response = $this->get($url)->assertNotFound();

            $this->assertStringStartsWith('application/json', $response->headers->get('Content-Type'));
            $response->assertDontSee('<div id="root">', escape: false);
        }
    }

    public function test_removed_user_directory_endpoints_stay_gone(): void
    {
        $this->getJson('/api/users')->assertNotFound();
        $this->postJson('/api/users', ['name' => 'x', 'email' => 'x@example.com', 'password' => 'password123'])->assertNotFound();
    }
}
