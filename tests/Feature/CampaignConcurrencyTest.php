<?php

namespace Tests\Feature;

use App\Audience\SegmentRule;
use App\Campaigns\CampaignReview;
use App\Generation\Draft;
use App\Models\Campaign;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ExampleBrief;
use Tests\Support\Race;
use Tests\Support\Texts;
use Tests\TestCase;

/**
 * Two requests for the same campaign at the very same moment, from two processes with their own database sessions
 * (two tabs, or a double click that reaches the server twice). See Tests\Support\Race. ON-3, ON-5.
 */
class CampaignConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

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

    protected function tearDown(): void
    {
        // The data here is committed for real; leave nothing behind for the test classes that run in a transaction.
        DB::statement('truncate messages, jobs, campaign_audiences, campaign_revisions, campaigns, recipient_events, recipients, demo_settings restart identity cascade');

        parent::tearDown();
    }

    public function test_of_two_simultaneous_approvals_exactly_one_goes_through(): void
    {
        $version = $this->getJson("/api/campaigns/{$this->campaign->id}")->json('data.audience.version');
        $approve = fn (): array => $this->outcome($this->postJson($this->url('approval'), ['revision' => 1, 'audience_version' => $version]));

        $race = Race::run('select id from campaigns where id = ? for update', [$this->campaign->id], [$approve, $approve]);

        $this->assertTrue($race['raced'], 'both requests were waiting for the campaign at the same time');
        $this->assertEqualsCanonicalizing([[200, null], [409, 'already_approved']], $race['results']);
        $this->assertSame(['approved', 1], [$this->campaign->refresh()->status->value, $this->campaign->approved_revision]);
        // One approval's messages and jobs: 2 SMS and 2 emails, each queued once (DECISIONS.md §17).
        $this->assertSame([4, 4], [DB::table('messages')->count(), DB::table('jobs')->count()]);
    }

    public function test_of_two_simultaneous_edits_on_the_same_revision_exactly_one_is_saved(): void
    {
        $save = fn (string $tab): \Closure => fn (): array => $this->outcome($this->postJson($this->url('revisions'), [
            'base_revision' => 1,
            'sms' => ['text' => "{$tab}: {{first_name}}"],
            'email' => ['subject' => 'Konu', 'body' => 'Gövde'],
            'en' => ['sms' => ['text' => 'Hi'], 'email' => ['subject' => 'Subject', 'body' => 'Body']],
        ]));

        $race = Race::run('select id from campaigns where id = ? for update', [$this->campaign->id], [$save('A'), $save('B')]);

        $this->assertTrue($race['raced'], 'both requests were waiting for the campaign at the same time');
        $this->assertEqualsCanonicalizing([[201, null], [409, 'stale_revision']], $race['results']);
        $this->assertSame(2, $this->campaign->refresh()->current_revision);
        $this->assertSame(2, $this->campaign->revisions()->count(), 'nothing was overwritten and no revision is missing');
    }

    public function test_a_rule_edit_and_approval_cannot_both_win_on_the_same_revision(): void
    {
        $version = $this->getJson("/api/campaigns/{$this->campaign->id}")->json('data.audience.version');
        $rule = ExampleBrief::rule();
        $rule['conditions'][0]['equals'] = 'Ankara';
        $texts = $this->campaign->currentRevision()->content()->toArray();
        $save = fn (): array => $this->outcome($this->postJson($this->url('revisions'), [
            'base_revision' => 1, 'rule' => $rule, ...$texts,
        ]));
        $approve = fn (): array => $this->outcome($this->postJson($this->url('approval'), [
            'revision' => 1, 'audience_version' => $version,
        ]));
        $race = Race::run('select id from campaigns where id = ? for update', [$this->campaign->id], [$save, $approve]);
        $this->assertTrue($race['raced']);
        $this->campaign->refresh();
        if ($this->campaign->isApproved()) {
            $this->assertSame([[409, 'already_approved'], [200, null]], $race['results']);
            $this->assertSame(1, $this->campaign->current_revision);
            $this->assertSame(ExampleBrief::rule(), $this->campaign->segmentRule()->toArray());
            $this->assertSame([4, 4], [DB::table('messages')->count(), DB::table('jobs')->count()]);
        } else {
            $this->assertSame([[201, null], [409, 'stale_revision']], $race['results']);
            $this->assertSame(2, $this->campaign->current_revision);
            $this->assertSame($rule, $this->campaign->segmentRule()->toArray());
            $this->assertSame([0, 0], [DB::table('messages')->count(), DB::table('jobs')->count()]);
        }
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array{int, string|null}
     */
    private function outcome($response): array
    {
        $code = $response->json('code');

        return [$response->getStatusCode(), is_string($code) ? $code : null];
    }

    private function url(string $action): string
    {
        return "/api/campaigns/{$this->campaign->id}/{$action}";
    }
}
