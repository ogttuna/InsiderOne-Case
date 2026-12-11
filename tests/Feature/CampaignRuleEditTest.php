<?php

namespace Tests\Feature;

use App\Audience\SegmentRule;
use App\Campaigns\CampaignReview;
use App\Generation\Draft;
use App\Models\Campaign;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ExampleBrief;
use Tests\Support\Texts;
use Tests\TestCase;

class CampaignRuleEditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
        $this->seed(ReferenceAudienceSeeder::class);
    }

    public function test_a_rule_only_edit_saves_a_new_revision_and_approval_uses_its_people(): void
    {
        $campaign = $this->campaign();
        $before = $this->getJson("/api/campaigns/{$campaign->id}")->assertOk()->json('data');
        $rule = $this->ankara();

        $data = $this->postJson("/api/campaigns/{$campaign->id}/revisions", [
            'base_revision' => 1, 'rule' => $rule, ...$campaign->currentRevision()->content()->toArray(),
        ])->assertCreated()->assertJsonPath('data.audience.counts.reachable', 1)->json('data');

        $this->assertSame($rule, $data['revision']['rule']);
        $this->assertEquals(ExampleBrief::rule(), $campaign->revision(1)->rule);
        $this->assertSame($rule, $campaign->refresh()->segmentRule()->toArray());
        $this->postJson("/api/campaigns/{$campaign->id}/approval", [
            'revision' => 1, 'audience_version' => $before['audience']['version'],
        ])->assertConflict()->assertJsonPath('code', 'stale_revision');
        $this->postJson("/api/campaigns/{$campaign->id}/approval", [
            'revision' => 2, 'audience_version' => $data['audience']['version'],
        ])->assertOk();
        $elif = (int) DB::table('recipients')->where('external_ref', 'ref-K5')->value('id');
        $this->assertSame([$elif], DB::table('messages')->distinct()->pluck('recipient_id')->all());
        $this->assertSame(2, DB::table('jobs')->count());
        $this->postJson("/api/campaigns/{$campaign->id}/revisions", [
            'base_revision' => 2, 'rule' => ExampleBrief::rule(), ...$campaign->currentRevision()->content()->toArray(),
        ])->assertConflict()->assertJsonPath('code', 'already_approved');
    }

    public function test_unsaved_rule_preview_uses_the_candidate_audience_and_writes_no_revision(): void
    {
        $campaign = $this->campaign();
        $elif = (int) DB::table('recipients')->where('external_ref', 'ref-K5')->value('id');
        $this->postJson("/api/campaigns/{$campaign->id}/preview", [
            'base_revision' => 1, 'rule' => $this->ankara(), 'recipient_id' => $elif,
            ...$campaign->currentRevision()->content()->toArray(),
        ])->assertOk()->assertJsonPath('data.audience.counts.matching', 1)
            ->assertJsonPath('data.recipient.first_name', 'Elif')
            ->assertJsonPath('data.rendered.sms.text', 'Merhaba Elif');
        $this->assertSame(ExampleBrief::rule(), $campaign->refresh()->segmentRule()->toArray());
        $this->assertSame(1, $campaign->revisions()->count());
        $this->assertSame(0, DB::table('campaign_audiences')->count());
    }

    public function test_invalid_or_empty_candidate_rules_are_not_silently_ignored(): void
    {
        $campaign = $this->campaign();
        foreach ([['conditions' => []], ['conditions' => [['type' => 'age', 'equals' => 30]]],
            ['conditions' => [['type' => 'activity', 'event' => 'purchase', 'happened' => true, 'within_days' => '7']]]] as $rule) {
            foreach (['preview', 'revisions'] as $action) {
                $this->postJson("/api/campaigns/{$campaign->id}/{$action}", [
                    'base_revision' => 1, 'rule' => $rule, ...$campaign->currentRevision()->content()->toArray(),
                ])->assertUnprocessable();
            }
        }
        $this->assertSame(1, $campaign->revisions()->count());
    }

    public function test_new_audience_personalization_is_checked_before_any_rule_or_text_is_saved(): void
    {
        $campaign = $this->campaign();
        DB::table('recipients')->where('external_ref', 'ref-K5')->update(['first_name' => str_repeat('A', 155)]);
        $this->postJson("/api/campaigns/{$campaign->id}/revisions", [
            'base_revision' => 1, 'rule' => $this->ankara(), ...$campaign->currentRevision()->content()->toArray(),
        ])->assertUnprocessable()->assertJsonPath('code', 'invalid_draft');
        $this->assertSame(1, $campaign->revisions()->count());
        $this->assertSame(ExampleBrief::rule(), $campaign->refresh()->segmentRule()->toArray());
    }

    public function test_a_different_rule_with_the_same_people_still_invalidates_an_old_revision(): void
    {
        $campaign = $this->campaign();
        $old = $this->getJson("/api/campaigns/{$campaign->id}")->json('data');
        $rule = ExampleBrief::rule();
        $rule['conditions'][1]['within_days'] = 29;
        $saved = $this->postJson("/api/campaigns/{$campaign->id}/revisions", [
            'base_revision' => 1, 'rule' => $rule, ...$campaign->currentRevision()->content()->toArray(),
        ])->assertCreated()->json('data');
        $this->assertSame($old['audience']['version'], $saved['audience']['version']);
        $this->postJson("/api/campaigns/{$campaign->id}/approval", [
            'revision' => 1, 'audience_version' => $old['audience']['version'],
        ])->assertConflict()->assertJsonPath('code', 'stale_revision');
        $this->postJson("/api/campaigns/{$campaign->id}/preview", [
            'base_revision' => 1, 'rule' => ExampleBrief::rule(), ...$campaign->currentRevision()->content()->toArray(),
        ])->assertConflict()->assertJsonPath('code', 'stale_revision');
    }

    public function test_a_rule_with_no_matches_can_be_saved_but_not_approved(): void
    {
        $campaign = $this->campaign();
        $rule = ['conditions' => [['type' => 'activity', 'event' => 'purchase', 'happened' => true, 'within_days' => 1]]];
        $data = $this->postJson("/api/campaigns/{$campaign->id}/revisions", [
            'base_revision' => 1, 'rule' => $rule, ...$campaign->currentRevision()->content()->toArray(),
        ])->assertCreated()->assertJsonPath('data.audience.counts.matching', 0)->json('data');
        $this->postJson("/api/campaigns/{$campaign->id}/approval", [
            'revision' => 2, 'audience_version' => $data['audience']['version'],
        ])->assertUnprocessable()->assertJsonPath('code', 'no_reachable_recipients');
    }

    public function test_a_stored_city_rule_stays_readable_when_its_last_recipient_moves(): void
    {
        $campaign = $this->campaign($this->ankara());
        DB::table('recipients')->where('city', 'Ankara')->update(['city' => 'İstanbul']);
        $this->getJson("/api/campaigns/{$campaign->id}")->assertOk()
            ->assertJsonPath('data.audience.counts.matching', 0)
            ->assertJsonPath('data.audience.rule', $this->ankara());
        // Reordering JSON object keys does not turn an unchanged, saved city into a new unsupported input.
        $rule = $this->ankara();
        $rule['conditions'][0] = ['equals' => 'Ankara', 'type' => 'city'];
        $this->postJson("/api/campaigns/{$campaign->id}/preview", [
            'base_revision' => 1, 'rule' => $rule, ...$campaign->currentRevision()->content()->toArray(),
        ])->assertOk()->assertJsonPath('data.audience.counts.matching', 0);
    }

    public function test_upgrading_historical_revisions_keeps_approved_messages_and_audiences_unchanged(): void
    {
        $campaign = $this->campaign();
        $data = $this->postJson("/api/campaigns/{$campaign->id}/revisions", [
            'base_revision' => 1,
            ...Texts::same(Draft::normalized('Yeni metin {{first_name}}', 'Konu', 'Gövde'))->toArray(),
        ])->assertCreated()->json('data');
        $this->postJson("/api/campaigns/{$campaign->id}/approval", [
            'revision' => 2, 'audience_version' => $data['audience']['version'],
        ])->assertOk();

        $tables = ['campaigns', 'campaign_audiences', 'messages', 'jobs'];
        $before = array_map(fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(), $tables);
        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_12_10_000001_add_rule_to_campaign_revisions.php');
        if (! method_exists($migration, 'up') || ! method_exists($migration, 'down')) {
            throw new \LogicException('Expected a reversible rule migration.');
        }
        // The old schema had one immutable rule per campaign, including every revision made before approval.
        $migration->down();
        $migration->up();

        $this->assertSame($before, array_map(fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(), $tables));
        foreach ($campaign->revisions()->get() as $revision) {
            $this->assertEquals(ExampleBrief::rule(), $revision->rule);
        }
        $this->getJson("/api/campaigns/{$campaign->id}")->assertOk()
            ->assertJsonPath('data.revision.number', 2)->assertJsonPath('data.status', 'approved');
    }

    /** @return array{conditions: list<array<string, mixed>>} */
    private function ankara(): array
    {
        $rule = ExampleBrief::rule();
        $rule['conditions'][0]['equals'] = 'Ankara';

        return $rule;
    }

    /** @param array<string, mixed>|null $rule */
    private function campaign(?array $rule = null): Campaign
    {
        return app(CampaignReview::class)->create('Brief', SegmentRule::fromArray($rule ?? ExampleBrief::rule()),
            Texts::same(Draft::normalized('Merhaba {{first_name}}', 'Konu', 'Gövde')));
    }
}
