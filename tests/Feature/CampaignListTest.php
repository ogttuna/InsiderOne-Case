<?php

namespace Tests\Feature;

use App\Audience\SegmentRule;
use App\Campaigns\CampaignReview;
use App\Generation\Draft;
use App\Models\Campaign;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ExampleBrief;
use Tests\Support\Texts;
use Tests\TestCase;

/**
 * GET /api/campaigns: pages of 20, newest first, filtered by status; the counts in `meta` cover every campaign, not
 * the page, so a filter shows how many campaigns it holds even when they span several pages.
 */
class CampaignListTest extends TestCase
{
    use RefreshDatabase;

    public function test_more_campaigns_than_a_page_are_all_reachable_page_by_page_with_counts_over_all_of_them(): void
    {
        $this->seed(ReferenceAudienceSeeder::class);
        $ids = [];
        for ($i = 1; $i <= 45; $i++) {
            $ids[] = $this->campaign("Kampanya {$i}")->id;
        }
        // Three of them approved, one on each page of all campaigns: the 2nd, the 23rd and the 44th newest.
        $newestFirst = array_reverse($ids);
        $approved = [$newestFirst[1], $newestFirst[22], $newestFirst[43]];
        foreach ($approved as $id) {
            $this->approve(Campaign::query()->findOrFail($id));
        }
        $counts = ['all' => 45, 'draft' => 42, 'approved' => 3];

        // Every campaign, newest first, exactly once over the three pages; the last page has the remaining five.
        $pages = [];
        foreach ([1, 2, 3] as $page) {
            $response = $this->getJson("/api/campaigns?page={$page}")->assertOk();
            $this->assertSame(
                ['page' => $page, 'per_page' => 20, 'pages' => 3, 'total' => 45, 'status' => null, 'counts' => $counts],
                $response->json('meta'),
            );
            $pages[] = $response->json('data.*.id');
        }
        $this->assertSame([20, 20, 5], array_map(count(...), $pages));
        $this->assertSame($newestFirst, array_merge(...$pages));

        // Without a page: the first one.
        $this->getJson('/api/campaigns')->assertOk()->assertJsonPath('meta.page', 1)->assertJsonPath('data.0.id', $newestFirst[0]);

        // Filtered: the total and the page count are the filter's; the counts stay those of every campaign.
        $this->getJson('/api/campaigns?status=approved')->assertOk()
            ->assertJsonPath('data.*.id', $approved)
            ->assertJsonPath('data.*.status', ['approved', 'approved', 'approved'])
            ->assertJsonPath('meta.total', 3)->assertJsonPath('meta.pages', 1)->assertJsonPath('meta.counts', $counts);
        $drafts = array_values(array_diff($newestFirst, $approved));
        $second = $this->getJson('/api/campaigns?status=draft&page=3')->assertOk();
        $this->assertSame(array_slice($drafts, 40), $second->json('data.*.id'));
        $this->assertSame([42, 3, 'draft'], [$second->json('meta.total'), $second->json('meta.pages'), $second->json('meta.status')]);

        // Past the last page: nothing listed, and the page count says where the last one is.
        $this->getJson('/api/campaigns?page=4')->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.pages', 3);
    }

    public function test_no_campaign_is_one_empty_page(): void
    {
        $this->getJson('/api/campaigns')->assertOk()->assertExactJson([
            'data' => [],
            'meta' => ['page' => 1, 'per_page' => 20, 'pages' => 1, 'total' => 0, 'status' => null, 'counts' => ['all' => 0, 'draft' => 0, 'approved' => 0]],
        ]);
    }

    public function test_a_page_or_status_that_is_not_valid_is_refused_with_a_reason(): void
    {
        foreach (['page=0' => 'page', 'page=iki' => 'page', 'page=1000001' => 'page', 'status=sent' => 'status'] as $query => $field) {
            $this->getJson("/api/campaigns?{$query}")->assertUnprocessable()->assertJsonValidationErrors([$field]);
        }
        $this->getJson('/api/campaigns?status=sent')->assertJsonPath('errors.status.0', 'Durum draft ya da approved olmalı.');
    }

    private function campaign(string $brief): Campaign
    {
        return app(CampaignReview::class)->create(
            $brief,
            SegmentRule::fromArray(ExampleBrief::rule()),
            Texts::same(Draft::normalized('Merhaba {{first_name}}!', 'Konu', 'Gövde')),
        );
    }

    private function approve(Campaign $campaign): void
    {
        $version = $this->getJson("/api/campaigns/{$campaign->id}")->json('data.audience.version');
        $this->postJson("/api/campaigns/{$campaign->id}/approval", ['revision' => 1, 'audience_version' => $version])->assertOk();
    }
}
