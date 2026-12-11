<?php

namespace Tests\Feature;

use App\Audience\SegmentRule;
use App\Campaigns\CampaignReview;
use App\Generation\Content;
use App\Generation\Draft;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ExampleBrief;
use Tests\Support\Texts;
use Tests\TestCase;

class SmsSegmentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
        $this->seed(ReferenceAudienceSeeder::class);
    }

    public function test_personalisation_changes_the_encoding_and_parts_without_splitting_delivery_records(): void
    {
        $content = Texts::same(Draft::normalized(str_repeat('A', 67).'{{first_name}}', 'Konu', 'Gövde'));
        $campaign = app(CampaignReview::class)->create('SMS parçaları', SegmentRule::fromArray(ExampleBrief::rule()), $content);
        $data = $this->getJson("/api/campaigns/{$campaign->id}")->assertOk()->json('data');
        $this->assertSame(['max' => 2, 'multipart' => 1], $data['checks']['sms_segments']);
        $this->assertSame(['max' => 0, 'multipart' => 0], $data['checks']['en']['sms_segments']);

        foreach (['K1' => ['UCS-2', 71, 2], 'K2' => ['GSM-7', 73, 1]] as $key => [$encoding, $units, $segments]) {
            $id = DB::table('recipients')->where('external_ref', "ref-{$key}")->value('id');
            $this->postJson("/api/campaigns/{$campaign->id}/preview", ['recipient_id' => $id, ...$content->toArray()])
                ->assertOk()->assertJsonPath('data.rendered.sms.transport', compact('encoding', 'units', 'segments'));
        }

        $this->postJson("/api/campaigns/{$campaign->id}/approval", ['revision' => 1, 'audience_version' => $data['audience']['version']])->assertOk();
        $this->assertSame(4, Message::query()->where('campaign_id', $campaign->id)->count());
        $this->assertSame(4, DB::table('jobs')->count());
        $this->assertSame([str_repeat('A', 67).'Ayşe', str_repeat('A', 67).'Mehmet'], Message::query()
            ->where('campaign_id', $campaign->id)->where('channel', 'sms')->orderBy('recipient_id')->pluck('body')->all());
    }

    public function test_each_variant_and_language_measures_the_exact_rendered_text_and_only_sms_recipients(): void
    {
        // This decomposed name is not normalised by MessageTemplate: measure what will actually be sent.
        DB::table('recipients')->where('external_ref', 'ref-K1')->update(['locale' => 'en-GB', 'first_name' => "e\u{0301}"]);
        DB::table('recipients')->where('external_ref', 'ref-K3')->update(['first_name' => str_repeat('😀', 150)]);
        $a = new Content(Draft::normalized('Hi {{first_name}}', 'Konu', 'Body'), Draft::normalized(str_repeat('A', 68).'{{first_name}}', 'Subject', 'Body'));
        $b = new Content(Draft::normalized('B', 'Konu', 'Body'), Draft::normalized(str_repeat('😀', 35).'{{first_name}}', 'Subject', 'Body'));
        $campaign = app(CampaignReview::class)->create('İki dil, iki varyant', SegmentRule::fromArray(ExampleBrief::rule()), $a, $b);
        $data = $this->getJson("/api/campaigns/{$campaign->id}")->assertOk()->json('data');
        $this->assertSame(['max' => 1, 'multipart' => 0], $data['checks']['sms_segments']);
        $this->assertSame(['max' => 1, 'multipart' => 0], $data['checks']['en']['sms_segments']);
        $this->assertSame(['max' => 2, 'multipart' => 1], $data['checks_b']['en']['sms_segments']);
        $id = DB::table('recipients')->where('external_ref', 'ref-K1')->value('id');
        $this->postJson("/api/campaigns/{$campaign->id}/preview", ['recipient_id' => $id, ...$a->toArray(), 'b' => $b->toArray()])
            ->assertOk()
            ->assertJsonPath('data.rendered.sms.transport', ['encoding' => 'UCS-2', 'units' => 70, 'segments' => 1])
            ->assertJsonPath('data.rendered_b.sms.transport', ['encoding' => 'UCS-2', 'units' => 72, 'segments' => 2]);
    }
}
