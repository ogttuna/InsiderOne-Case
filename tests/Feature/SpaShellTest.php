<?php

namespace Tests\Feature;

use Tests\TestCase;

class SpaShellTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_root_serves_the_spa_shell(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertViewIs('app')
            ->assertSee('<div id="app"></div>', escape: false);
    }

    public function test_client_side_routes_fall_back_to_the_spa_shell(): void
    {
        $this->get('/campaigns/42/report')
            ->assertOk()
            ->assertViewIs('app');
    }

    public function test_unknown_api_routes_return_json_not_the_spa_shell(): void
    {
        $this->get('/api/does-not-exist')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['message'])
            ->assertJsonPath('message', 'Aranan kayıt bulunamadı.')
            ->assertJsonPath('code', 'not_found');
    }

    public function test_api_does_not_grant_cross_origin_access(): void
    {
        $this->withHeaders([
            'Origin' => 'https://evil.example',
            'Access-Control-Request-Method' => 'POST',
        ])->options('/api/anything')
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_health_check_endpoint_responds(): void
    {
        $this->get('/up')->assertOk();
    }
}
