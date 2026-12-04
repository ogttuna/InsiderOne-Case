<?php

namespace Tests\Feature;

use App\Audience\SegmentRule;
use App\Campaigns\CampaignReview;
use App\Generation\Draft;
use App\Models\Campaign;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ExampleBrief;
use Tests\Support\Texts;
use Tests\TestCase;

/**
 * Another site opened in the same browser cannot save or approve anything through the API (DECISIONS.md §16).
 * Each attack is aimed at the approval, the most consequential request; the same middleware guards the whole API.
 */
class SameOriginApiTest extends TestCase
{
    use RefreshDatabase;

    private Campaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
        $this->seed(ReferenceAudienceSeeder::class);
        $this->campaign = app(CampaignReview::class)->create(
            'Örnek brief',
            SegmentRule::fromArray(ExampleBrief::rule()),
            Texts::same(Draft::normalized('Merhaba {{first_name}}', 'Konu', 'Gövde')),
        );
    }

    /**
     * @param  array<string, string>  $server
     */
    #[DataProvider('crossSiteRequests')]
    public function test_a_request_from_another_site_cannot_approve(array $server, string $body, int $status, string $code, ?string $host = null): void
    {
        $url = ($host === null ? '' : "http://{$host}").$this->approvalUrl();

        // The body is a complete, valid approval: only where it comes from is wrong.
        $this->call('POST', $url, [], [], [], $server, sprintf($body, $this->audienceVersion()))
            ->assertStatus($status)
            ->assertJsonPath('code', $code);

        $this->assertSame('draft', $this->campaign->refresh()->status->value);
    }

    /**
     * @return iterable<string, array{0: array<string, string>, 1: string, 2: int, 3: string, 4?: string}>
     */
    public static function crossSiteRequests(): iterable
    {
        $json = ['CONTENT_TYPE' => 'application/json'];
        $body = '{"revision": 1, "audience_version": "%s"}';

        yield 'fetch from another site' => [[...$json, 'HTTP_ORIGIN' => 'https://evil.example', 'HTTP_SEC_FETCH_SITE' => 'cross-site'], $body, 403, 'cross_origin'];
        yield 'another app on localhost (same site, other port)' => [[...$json, 'HTTP_ORIGIN' => 'http://localhost:5173', 'HTTP_SEC_FETCH_SITE' => 'same-site'], $body, 403, 'cross_origin'];
        yield 'Origin without Sec-Fetch-Site' => [[...$json, 'HTTP_ORIGIN' => 'http://evil.example'], $body, 403, 'cross_origin'];
        yield 'Sec-Fetch-Site without Origin' => [[...$json, 'HTTP_SEC_FETCH_SITE' => 'cross-site'], $body, 403, 'cross_origin'];
        yield 'sandboxed page (Origin: null)' => [[...$json, 'HTTP_ORIGIN' => 'null'], $body, 403, 'cross_origin'];
        // A plain HTML form needs no CORS preflight; its body is never JSON.
        yield 'HTML form' => [['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], 'revision=1&audience_version=%s', 415, 'json_required'];
        yield 'JSON smuggled as text/plain' => [['CONTENT_TYPE' => 'text/plain'], $body, 415, 'json_required'];
        // DNS rebinding: a hostile name resolved to 127.0.0.1 still arrives with its own Host.
        yield 'hostile host name' => [$json, $body, 403, 'untrusted_host', 'evil.example:8000'];
    }

    public function test_the_apps_own_page_can_approve(): void
    {
        $this->call('POST', $this->approvalUrl(), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost:8000',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ], sprintf('{"revision": 1, "audience_version": "%s"}', $this->audienceVersion()))->assertOk();

        $this->assertSame('approved', $this->campaign->refresh()->status->value);
    }

    public function test_reads_from_a_hostile_host_name_are_refused_and_generation_is_guarded_too(): void
    {
        $this->getJson('http://evil.example:8000/api/campaigns')->assertForbidden();
        $this->withHeaders(['Origin' => 'https://evil.example'])
            ->postJson('/api/generations', ['brief' => 'Herhangi bir brief'])
            ->assertForbidden();
    }

    private function audienceVersion(): string
    {
        return (string) $this->getJson("/api/campaigns/{$this->campaign->id}")->json('data.audience.version');
    }

    private function approvalUrl(): string
    {
        return "/api/campaigns/{$this->campaign->id}/approval";
    }
}
